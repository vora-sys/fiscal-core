<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;

/** A single guarded read-only query. No event send, internal retry or implicit correction. */
final class NFeCorrectionQueryClient
{
    public function __construct(private readonly NFeRuntime $runtime) {}

    public function query(NFeConfiguration $configuration, PfxMaterial $material, DateTimeImmutable $at,
        NFeCorrectionQueryRequest $query, callable $beforeQuery): NFeCorrectionObservation
    {
        $query->assertConfiguration($configuration);
        $interpreter = new NFeCorrectionQueryInterpreter($configuration->schema);

        return $this->runtime->execute($configuration, $material, $at,
            static function (OperationTools $tools) use ($query, $beforeQuery, $interpreter): NFeCorrectionObservation {
                $started = false;
                try {
                    $response = $tools->queryKey($query->document->accessKey, $query->document->environment,
                        static function (string $hash) use ($beforeQuery, &$started): void {
                            $beforeQuery($hash);
                            $started = true;
                        });
                } catch (\Throwable $error) {
                    if (! $started) {
                        throw $error;
                    }

                    return new NFeCorrectionObservation($interpreter->transportFailure(), null);
                }

                return new NFeCorrectionObservation($interpreter->interpret($response, $query), $response);
            });
    }
}
