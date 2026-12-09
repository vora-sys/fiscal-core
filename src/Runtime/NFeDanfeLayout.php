<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;
use NFePHP\DA\NFe\Danfe;

/** @internal Fixed layout extension: no logo, paths, HTML, network or ambient print clock. */
final class NFeDanfeLayout extends Danfe
{
    public function __construct(#[\SensitiveParameter] string $xml, private readonly DateTimeImmutable $printedAt)
    {
        parent::__construct($xml);
    }

    public function toDateTime($input): DateTimeImmutable|false
    {
        // DA 1.1.7 otherwise interprets an absent departure instant as "now" in the process timezone.
        if (! is_string($input) || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})\z/D', $input)) {
            return false;
        }

        return DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $input);
    }

    protected function rodape($x): void
    {
        $y = $this->maxH - 4;
        if ($this->orientacao === 'P') {
            $w = $this->wPrint;
        } else {
            $w = $this->wPrint - $this->wCanhoto;
            $x = $this->wCanhoto;
        }
        $font = ['font' => $this->fontePadrao, 'size' => 6, 'style' => 'I'];
        $text = 'Impresso em '.$this->printedAt->format('d/m/Y').' as '.$this->printedAt->format('H:i:s');
        $this->pdf->textBox($x, $y, $w, 0, $text, $font, 'T', 'L', false);
        $this->pdf->textBox($x, $y, $w, 0, 'Powered by NFePHP®', $font, 'T', 'R', false, '');
    }
}
