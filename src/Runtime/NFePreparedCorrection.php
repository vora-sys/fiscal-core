<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** Retain these exact signed event/batch bytes through the caller's artifact boundary. */
final class NFePreparedCorrection implements \JsonSerializable
{
    public const USAGE_CONDITIONS = 'A Carta de Correcao e disciplinada pelo paragrafo 1o-A do art. 7o do Convenio S/N, de 15 de dezembro de 1970 e pode ser utilizada para regularizacao de erro ocorrido na emissao de documento fiscal, desde que o erro nao esteja relacionado com: I - as variaveis que determinam o valor do imposto tais como: base de calculo, aliquota, diferenca de preco, quantidade, valor da operacao ou da prestacao; II - a correcao de dados cadastrais que implique mudanca do remetente ou do destinatario; III - a data de emissao ou de saida.';

    private function __construct(
        #[\SensitiveParameter] private readonly string $xml,
        #[\SensitiveParameter] private readonly string $batch,
        public readonly NFeCorrectionRequest $expected,
        public readonly string $schema,
        private readonly string $issuerLegalName,
        public readonly string $signerFingerprint,
        public readonly string $xmlHash,
        public readonly string $requestHash,
    ) {}

    public static function restore(NFeConfiguration $configuration, #[\SensitiveParameter] string $signedXml, NFeCorrectionRequest $expected): self
    {
        $expected->assertConfiguration($configuration);
        if (trim($signedXml) !== $signedXml || str_contains($signedXml, '<?xml')) {
            throw new RuntimeException('Prepared correction must contain only exact event element bytes.');
        }
        $dom = NFeCorrectionXml::load($signedXml, 'evento', NFeCorrectionXml::MAX_REQUEST_BYTES);
        NFeCorrectionXml::validate($dom, $configuration->schema, 'CCe');
        $root = $dom->documentElement;
        $info = NFeDocumentXml::child($root, 'infEvento');
        $details = NFeDocumentXml::child($info, 'detEvento');
        $author = strlen($configuration->document) === 11 ? 'CPF' : 'CNPJ';
        if ($root->getAttribute('versao') !== '1.00' || $info->getAttribute('Id') !== $expected->eventId()
            || NFeDocumentXml::value($info, 'cOrgao') !== substr($expected->accessKey, 0, 2)
            || NFeDocumentXml::value($info, 'tpAmb') !== (string) $expected->environment
            || NFeDocumentXml::value($info, $author) !== $configuration->document
            || NFeDocumentXml::value($info, 'chNFe') !== $expected->accessKey
            || NFeDocumentXml::value($info, 'dhEvento') !== $expected->occurredAt
            || NFeDocumentXml::value($info, 'tpEvento') !== '110110' || NFeDocumentXml::value($info, 'nSeqEvento') !== (string) $expected->sequence
            || NFeDocumentXml::value($info, 'verEvento') !== '1.00' || $details->getAttribute('versao') !== '1.00'
            || NFeDocumentXml::value($details, 'descEvento') !== 'Carta de Correcao'
            || NFeDocumentXml::value($details, 'xCondUso') !== self::USAGE_CONDITIONS
            || NFeDocumentXml::value($details, 'xCorrecao') !== $expected->correction) {
            throw new RuntimeException('Correction XML does not match expected request.');
        }
        $fingerprint = self::signature($root, $info, $expected->eventId());
        $batch = '<envEvento xmlns="'.NFeDocumentXml::NS.'" versao="1.00"><idLote>'.$expected->batchId.'</idLote>'.$signedXml.'</envEvento>';
        $batchDom = NFeCorrectionXml::load($batch, 'envEvento', NFeCorrectionXml::MAX_REQUEST_BYTES);
        NFeCorrectionXml::validate($batchDom, $configuration->schema, 'envCCe');

        return new self($signedXml, $batch, $expected, $configuration->schema, $configuration->legalName, $fingerprint,
            hash('sha256', $signedXml), hash('sha256', $batch));
    }

    private static function signature(\DOMElement $root, \DOMElement $info, string $id): string
    {
        try {
            return NFeEventSignature::verify($root, $info, $id);
        } catch (RuntimeException $e) {
            throw new RuntimeException(str_replace(['Event', 'event'], ['Correction', 'correction'], $e->getMessage()));
        }
    }

    public function assertConfiguration(NFeConfiguration $configuration): void
    {
        $this->expected->assertConfiguration($configuration);
        if ($configuration->schema !== $this->schema || $configuration->legalName !== $this->issuerLegalName) {
            throw new RuntimeException('Prepared correction configuration mismatch.');
        }
    }

    public function signedXml(): string
    {
        return $this->xml;
    }

    public function requestXml(): string
    {
        return $this->batch;
    }

    public function jsonSerialize(): array
    {
        return ['prepared_correction' => true, 'schema' => $this->schema, 'xml_hash' => $this->xmlHash, 'request_hash' => $this->requestHash];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    public function __serialize(): array
    {
        throw new RuntimeException('Prepared correction cannot be serialized.');
    }
}
