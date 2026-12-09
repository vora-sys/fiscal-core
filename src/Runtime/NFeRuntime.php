<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;
use NFePHP\NFe\Tools;
use ReflectionClass;

/** No tenant authority is inferred by this SDK. Authorize before entering this boundary. */
final class NFeRuntime
{
    public function __construct(private readonly SoapTransportFactory $transports) {}

    /**
     * Callback must not retain tools, transport or secrets. Return a sanitized result.
     * Business/transport failures propagate; bootstrap failures have sanitized messages.
     */
    public function execute(
        NFeConfiguration $configuration,
        PfxMaterial $material,
        DateTimeImmutable $at,
        callable $operation,
    ): mixed {
        $package = dirname((new ReflectionClass(Tools::class))->getFileName(), 2);
        if (! is_dir($package.'/schemes/'.$configuration->schema)) {
            throw new RuntimeException('Requested NFe schema is not installed.');
        }

        $certificate = $material->parse($at);
        $directory = sys_get_temp_dir().'/fiscal-operation-'.bin2hex(random_bytes(24));
        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('Unable to create private operation directory.');
        }

        try {
            try {
                $tools = new OperationTools($configuration->toToolsJson($at), $certificate);
                $tools->loadSoapClass($this->transports->create($certificate, $directory));
                $tools->model($configuration->model);
                if ($configuration->qrCodeVersion !== null) {
                    $tools->forceQRCodeVersion($configuration->qrCodeVersion);
                }
            } catch (\Throwable) {
                throw new RuntimeException('Unable to initialize explicit NFe runtime.');
            }

            return $operation($tools);
        } finally {
            // Drop library objects before removing any certificate files they created.
            unset($tools, $certificate);
            self::removeDirectory($directory);
        }
    }

    private static function removeDirectory(string $directory): void
    {
        $entries = scandir($directory);
        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $directory.'/'.$entry;
                if (is_dir($path) && ! is_link($path)) {
                    self::removeDirectory($path);
                } else {
                    unlink($path);
                }
            }
        }
        rmdir($directory);
    }
}
