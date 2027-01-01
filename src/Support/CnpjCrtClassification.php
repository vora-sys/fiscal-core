<?php

namespace sabbajohn\FiscalCore\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Public CNPJ data is evidence for a CRT suggestion, not an accounting declaration.
 * Call on raw provider data (before legacy missing/null-to-false mapping).
 */
final class CnpjCrtClassification
{
    /**
     * @param array<string,mixed> $source
     * @return array{crt:?int,status:string,fonte:?string,observado_em:string,fonte_atualizado_em:?string,optante_simples:?bool,optante_mei:?bool,requer_confirmacao:true,motivo:string}
     */
    public static function fromLookup(array $source, ?DateTimeImmutable $observedAt = null): array
    {
        $observedAt ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $day = $observedAt->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('Y-m-d');
        [$simples, $simplesConflict] = self::flag($source, 'opcao_pelo_simples', 'opcaoPeloSimples');
        [$mei, $meiConflict] = self::flag($source, 'opcao_pelo_mei', 'opcaoPeloMei');
        $updated = self::text($source['simples_atualizado_em'] ?? null)
            ?? self::text($source['atualizado_em'] ?? null);
        $result = [
            'crt' => null,
            'status' => 'indeterminado',
            'fonte' => self::text($source['_source'] ?? null),
            'observado_em' => $observedAt->format(DATE_ATOM),
            'fonte_atualizado_em' => $updated,
            'optante_simples' => $simples,
            'optante_mei' => $mei,
            'requer_confirmacao' => true,
            'motivo' => 'evidencia_incompleta',
        ];

        if ($simplesConflict || $meiConflict || ($simples === false && $mei === true)) {
            return array_replace($result, ['status' => 'conflitante', 'motivo' => 'indicadores_conflitantes']);
        }

        // Do not extrapolate historical option/exclusion dates into current flags.
        // If the known update predates a transition or a new calendar year, obtain fresh evidence.
        $updatedDay = self::date($updated);
        if ($updatedDay !== null && (
            $updatedDay > $day || substr($updatedDay, 0, 4) < substr($day, 0, 4)
        )) {
            return array_replace($result, ['motivo' => 'fonte_desatualizada']);
        }

        foreach ([
            [$simples, 'data_opcao_pelo_simples', 'data_exclusao_do_simples'],
            [$mei, 'data_opcao_pelo_mei', 'data_exclusao_do_mei'],
        ] as [$flag, $startKey, $endKey]) {
            $start = self::date($source[$startKey] ?? null);
            $end = self::date($source[$endKey] ?? null);
            $latestEffectiveEvent = max(
                $start !== null && $start <= $day ? $start : '',
                $end !== null && $end <= $day ? $end : '',
            );
            if ($updatedDay !== null && $latestEffectiveEvent > $updatedDay) {
                return array_replace($result, ['motivo' => 'fonte_desatualizada']);
            }
            if ($flag === true && (
                ($start !== null && $start > $day)
                || ($end !== null && $end <= $day && ($start === null || $start <= $end))
            )) {
                return array_replace($result, ['status' => 'conflitante', 'motivo' => 'datas_conflitantes']);
            }
            if ($flag === false && $start !== null && $start <= $day
                && ($end === null || $end > $day || $end < $start)) {
                return array_replace($result, ['status' => 'conflitante', 'motivo' => 'datas_conflitantes']);
            }
        }

        if ($mei === true) {
            return array_replace($result, ['crt' => 4, 'status' => 'sugerido', 'motivo' => 'optante_mei']);
        }
        if ($simples === true && $mei === false) {
            // Public Simples data does not prove the state ICMS sublimit (CRT 1 vs 2).
            return array_replace($result, ['crt' => 1, 'status' => 'sugerido', 'motivo' => 'pendente_sublimite']);
        }
        if ($simples === false && $mei === false) {
            return array_replace($result, ['crt' => 3, 'status' => 'sugerido', 'motivo' => 'nao_optante']);
        }

        return $result;
    }

    /** @return array{?bool,bool} */
    private static function flag(array $source, string $key, string $alias): array
    {
        $primary = self::boolean($source[$key] ?? null);
        $secondary = self::boolean($source[$alias] ?? null);
        if ($primary !== null && $secondary !== null && $primary !== $secondary) {
            return [null, true];
        }
        return [$primary ?? $secondary, false];
    }

    private static function boolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        return match (strtolower(trim((string) $value))) {
            '1', 'true', 'sim', 's', 'yes' => true,
            '0', 'false', 'não', 'nao', 'n', 'no' => false,
            default => null,
        };
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|[T ])/', trim($value), $parts)) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            ? implode('-', array_slice($parts, 1))
            : null;
    }
}
