<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;
use DateTimeZone;

/** Offline print representation. The caller supplies the frozen print instant and cancellation fact. */
final class NFeDanfe implements \JsonSerializable
{
    private function __construct(
        #[\SensitiveParameter] private readonly string $pdf,
        public readonly string $sha256,
        public readonly string $sourceSha256,
        public readonly string $printedAt,
        public readonly bool $cancelled,
    ) {}

    public static function fromProcessed(NFeProcessedEmission $source, DateTimeImmutable $printedAt, bool $cancelled = false): self
    {
        if (! extension_loaded('gd')) {
            throw new RuntimeException('DANFE requires GD.');
        }
        $date = $printedAt->setTimezone(new DateTimeZone('UTC'))->format('YmdHis');
        if (! preg_match('/\A\d{14}\z/D', $date)) {
            throw new RuntimeException('DANFE print instant is unsupported.');
        }
        $dom = NFeDocumentXml::loadProcessed($source->xml());
        $nfe = NFeDocumentXml::child($dom->documentElement, 'NFe');
        $ide = NFeDocumentXml::child(NFeDocumentXml::child($nfe, 'infNFe'), 'ide');
        if (! in_array(NFeDocumentXml::child($ide, 'tpImp')->textContent, ['1', '2'], true)) {
            throw new RuntimeException('DANFE supports portrait or landscape NF-e only.');
        }
        try {
            $layout = new NFeDanfeLayout($source->xml(), $printedAt);
            $layout->setCancelFlag($cancelled);
            $pdf = $layout->render();
        } catch (\Throwable) {
            // Do not expose XML, customer fields or vendor exception arguments.
            throw new RuntimeException('DANFE rendering failed.');
        }
        if (! is_string($pdf) || strlen($pdf) > 5242880 || ! str_starts_with($pdf, '%PDF-') || ! str_ends_with(rtrim($pdf), '%%EOF')) {
            throw new RuntimeException('DANFE output is invalid or exceeds its limit.');
        }
        // The pinned FPDF writer emits this single, fixed-width Info entry. Preserve xref offsets.
        // The footer has already used the same explicit instant; no process clock/timezone is changed.
        $pdf = preg_replace_callback('/^\/CreationDate \(D:\d{14}\)$/m', static fn () => '/CreationDate (D:'.$date.')', $pdf, -1, $count);
        if (! is_string($pdf) || $count !== 1) {
            throw new RuntimeException('DANFE metadata format is unsupported.');
        }

        return new self($pdf, hash('sha256', $pdf), $source->sha256, $printedAt->format('Y-m-d\TH:i:sP'), $cancelled);
    }

    public function pdf(): string
    {
        return $this->pdf;
    }

    public function jsonSerialize(): array
    {
        return ['danfe' => true, 'sha256' => $this->sha256, 'bytes' => strlen($this->pdf), 'source_sha256' => $this->sourceSha256,
            'printed_at' => $this->printedAt, 'cancelled' => $this->cancelled];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    public function __serialize(): array
    {
        throw new RuntimeException('DANFE cannot be serialized.');
    }
}
