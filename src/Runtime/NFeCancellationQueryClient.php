<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;

/** A single guarded read-only query. No event send, internal retry or implicit cancellation. */
final class NFeCancellationQueryClient
{
    public function __construct(private readonly NFeRuntime $runtime) {}

    public function query(NFeConfiguration $configuration, PfxMaterial $material, DateTimeImmutable $at,
        NFePreparedCancellation $prepared, callable $beforeQuery): NFeCancellationObservation
    {
        $prepared->assertConfiguration($configuration);
        $interpreter = new NFeCancellationQueryInterpreter($configuration->schema);

        return $this->runtime->execute($configuration, $material, $at,
            static function (OperationTools $tools) use ($prepared, $beforeQuery, $interpreter): NFeCancellationObservation {
                $started = false;
                try {
                    $response = $tools->queryKey($prepared->expected->accessKey, $prepared->expected->environment,
                        static function (string $hash) use ($beforeQuery, &$started): void {
                            $beforeQuery($hash);
                            $started = true;
                        });
                } catch (\Throwable $error) {
                    if (! $started) {
                        throw $error;
                    }

                    return new NFeCancellationObservation($interpreter->transportFailure(), null);
                }

                return new NFeCancellationObservation($interpreter->interpret($response, $prepared), $response);
            });
    }
}
