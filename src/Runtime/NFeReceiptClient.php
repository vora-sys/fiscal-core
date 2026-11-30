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
        $expected->assertConfiguration($configuration);
        if ($configuration->model !== 55 || ! preg_match('/^[0-9]{15}$/D', $receipt)) {
            throw new RuntimeException('Invalid NFe receipt query.');
        }
        $interpreter = new NFeResponseInterpreter($configuration->schema);

        return $this->runtime->execute($configuration, $certificate, $at,
            static function (OperationTools $tools) use ($expected, $receipt, $interpreter): NFeOperationResult {
                try {
                    $response = $tools->sefazConsultaRecibo($receipt, $expected->environment);
                } catch (\Throwable) {
                    return $interpreter->transportFailure();
                }

                return $interpreter->receipt($response, $expected, $receipt);
            });
    }
}
