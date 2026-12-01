<?php

declare(strict_types=1);

namespace Tests\Support;

use sabbajohn\FiscalCore\Support\NFSeCatalogRuntime;
use sabbajohn\FiscalCore\Support\ProviderRegistry;

/** Roteamentos sinteticos apenas para contratos de adapters legados, com reset entre casos. */
final class NFSeMunicipalContractFixture
{
    private static bool $active = false;

    private const METHODS = [
        'test_facade_emitir_completo_returns_issweb_document_and_official_url',
        'test_facade_consultar_disponibilidade_issweb_uses_consulta_and_official_url',
        'test_facade_bootstraps_municipal_runtime_from_config_and_certificate',
        'test_facade_fails_clearly_when_fiscal_im_is_missing_for_municipal_provider',
        'test_make_provider_preserves_runtime_environment_without_reloading_config',
        'test_facade_maps_south_priority_cities_to_expected_families',
        'test_facade_maps_presidente_figueiredo_to_issweb_provider',
        'test_facade_maps_rio_preto_da_eva_to_issweb_provider',
        'test_facade_maps_castanhal_to_abrasf_shared_provider',
        'test_resolve_castanhal_by_name_and_ibge',
        'test_resolve_north_coast_sc_municipios_by_slug',
        'test_resolve_presidente_figueiredo_by_slug',
        'test_resolve_rio_preto_da_eva_by_slug',
        'test_resolve_castanhal_to_abrasf_shared',
        'test_resolve_north_coast_sc_municipios',
        'test_resolve_presidente_figueiredo_to_issweb_am',
        'test_resolve_rio_preto_da_eva_to_issweb_am',
        'test_ignore_invalid_operational_override_provider',
        'test_demo_payload_can_be_resolved_from_catalog_payload_defaults_for_issweb_municipio',
        'test_demo_payload_uses_canonized_defaults_for_priority_municipios',
    ];

    public static function forTest(string $method): void
    {
        if (! in_array($method, self::METHODS, true)) {
            return;
        }
        self::$active = true;
        NFSeCatalogRuntime::configure(static function (string $catalog, array $fallback) use ($method): array {
            if ($catalog !== 'municipalities') {
                return $fallback;
            }
            $families = ['4208203' => 'PUBLICA', '4203204' => 'PUBLICA', '4202008' => 'PUBLICA', '4208302' => 'PUBLICA', '4211306' => 'PUBLICA',
                '1303536' => 'ISSWEB_AM', '1303569' => 'ISSWEB_AM', '1502400' => 'ABRASF_SHARED'];
            if ($method === 'test_facade_maps_south_priority_cities_to_expected_families') {
                unset($families['4202008']);
            }
            foreach ($families as $ibge => $family) {
                $row = $fallback['municipios'][$ibge];
                $row['provider_family'] = $family;
                $row['schema_package'] = $family === 'ISSWEB_AM' ? 'ISSWEB' : $family;
                $row['homologado'] = false;
                $row['provider_note'] = 'Fixture sintetico de contrato municipal.';
                unset($row['national_migration_policy']);
                if ($family === 'ISSWEB_AM') {
                    $row['payload_defaults'] = ['tomador' => ['razao_social' => 'Cliente '.$row['nome'].' Ltda'],
                        'servico' => ['tipo_documento' => '001', 'local_prestacao' => ['codigo_municipio' => (string) $ibge]]];
                } elseif ($ibge === '1502400' || $ibge === 1502400) {
                    $row['payload_defaults'] = ['rps' => ['numero' => '123'], 'servico' => ['descricao' => 'Servico de homologacao NFSe para Castanhal.', 'local_prestacao' => ['codigo_municipio' => '1502400']]];
                }
                $fallback['municipios'][$ibge] = $row;
            }

            return $fallback;
        }, static fn (): string => 'unit-municipal-contract-v1');
        ProviderRegistry::getInstance()->reload();
    }

    public static function reset(): void
    {
        if (self::$active) {
            NFSeCatalogRuntime::configure(null);
            self::$active = false;
            ProviderRegistry::getInstance()->reload();
        }
    }
}
