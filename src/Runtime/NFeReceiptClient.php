<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;

/** One read-only SEFAZ operation, no emission/hidden retry/global configuration. */
final class NFeReceiptClient
{
    public function __construct(private readonly NFeRuntime $runtime) {}

    public function query(
        NFeConfiguration $configuration,
        PfxMaterial $certificate,
        DateTimeImmutable $at,
        NFeExpectedDocument $expected,
        string $receipt,
    ): NFeOperationResult {
        return $this->observe($configuration, $certificate, $at, $expected, $receipt)->result;
    }

    /** Preserves bounded raw evidence for caller-owned durable reconciliation. */
    public function observe(
        NFeConfiguration $configuration,
        PfxMaterial $certificate,
        DateTimeImmutable $at,
        NFeExpectedDocument $expected,
        string $receipt,
        ?callable $beforeQuery = null,
    ): NFeQueryResult {
        $expected->assertConfiguration($configuration);
        if ($configuration->model !== 55 || ! preg_match('/^[0-9]{15}$/D', $receipt)) {
            throw new RuntimeException('Invalid NFe receipt query.');
        }
        $interpreter = new NFeResponseInterpreter($configuration->schema);

        return $this->runtime->execute($configuration, $certificate, $at,
            static function (OperationTools $tools) use ($expected, $receipt, $interpreter, $beforeQuery): NFeQueryResult {
                $queryStarted = false;
                try {
                    $response = $tools->queryReceipt($receipt, $expected->environment, static function (string $hash) use ($beforeQuery, &$queryStarted): void {
                        if ($beforeQuery !== null) {
                            $beforeQuery($hash);
                        }
                        $queryStarted = true;
                    });
                } catch (\Throwable $error) {
                    if (! $queryStarted) {
                        throw $error;
                    }

                    return new NFeQueryResult($interpreter->transportFailure(), null);
                }

                return new NFeQueryResult($interpreter->receipt($response, $expected, $receipt), $response);
            });
    }
}
