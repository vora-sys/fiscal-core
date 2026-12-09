<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;

/** One explicit key/protocol query. Never sends an emission or retries internally. */
final class NFeKeyClient
{
    public function __construct(private readonly NFeRuntime $runtime) {}

    public function query(
        NFeConfiguration $configuration,
        PfxMaterial $certificate,
        DateTimeImmutable $at,
        NFeExpectedDocument $expected,
        ?callable $beforeQuery = null,
    ): NFeQueryResult {
        $expected->assertConfiguration($configuration);
        if ($configuration->model !== 55) {
            throw new RuntimeException('Invalid NFe key query.');
        }
        $interpreter = new NFeResponseInterpreter($configuration->schema);

        return $this->runtime->execute($configuration, $certificate, $at,
            static function (OperationTools $tools) use ($expected, $interpreter, $beforeQuery): NFeQueryResult {
                $queryStarted = false;
                try {
                    $response = $tools->queryKey($expected->accessKey, $expected->environment, static function (string $hash) use ($beforeQuery, &$queryStarted): void {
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

                return new NFeQueryResult($interpreter->key($response, $expected), $response);
            });
    }
}
