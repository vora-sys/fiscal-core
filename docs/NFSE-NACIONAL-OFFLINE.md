# Preparação offline da DPS do Emissor Nacional

A referência conferida em 08/12/2026 é a NT SE/CGNFS-e 009 v1.02, com o Anexo VI v1.04.02 e o Anexo VII de `cIndOp` v1.03.00. O Portal anunciou a implantação dos Releases 1 a 3 em 08/12 com coexistência temporária dos endpoints da NT 004. Os XSDs disponíveis para conferência nos portais eram os pacotes 1.01 de 09/02 e 24/11. O pacote final e os novos endpoints precisam de confirmação antes da integração com a SEFIN. [Nota Técnica 009](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/rtc/nt-009-se-cgnfse-v1-02.pdf) · [Anexos oficiais](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/rtc) · [Aviso de implantação atualizado](https://www.gov.br/nfse/pt-br/noticias/releases-1-2-e-3-da-nota-tecnica-009-entram-em-producao-em-07-de-dezembro)

| Revisão selecionada no SDK | Perfil para preparação offline | `versao` XML | Pacote |
| --- | --- | --- | --- |
| `nt004-20260209` | Produção | `1.01` | [ZIP oficial de 09/02](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/esquemas-xsd-v1.01-20260209.zip/@@download/file) |
| `nt009-restrita-20261124` | Produção restrita | `1.01` | [ZIP oficial de 24/11](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/producao-restrita/esquemas-xsd-producao-restrita-20261124.zip/@@download/file) |

O `cIndOp` da produção restrita usa as 28 linhas marcadas com `indNFSe = S` no Anexo VII v1.03.00 a partir da competência de 01/11/2026. O SDK confere o código no domínio selecionado. A aplicação publica as regras que escolhem o indicador e resolve as classificações e os cálculos. [Anexo VII](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/rtc/anexovii-indop_ibscbs_v1-03-00-nt009.xlsx/@@download/file) · [Cronograma oficial](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/atualizacoes-e-implantacoes/cronograma-das-releases-da-nota-tecnica-009)

## Contrato do SDK

```php
use sabbajohn\FiscalCore\Runtime\NfseDpsConfiguration;
use sabbajohn\FiscalCore\Runtime\NfseDpsLayout;
use sabbajohn\FiscalCore\Runtime\NfseDpsPreparer;
use sabbajohn\FiscalCore\Runtime\NfsePreparedDps;

$layout = NfseDpsLayout::open('nt009-restrita-20261124');
$configuration = new NfseDpsConfiguration($layout, $documentoEmitente, $municipio, $papelEmitente);
$preparer = new NfseDpsPreparer;
$preview = $preparer->preview($configuration, $camposInfDps);
$prepared = $preparer->prepare($configuration, $materialPfx, $instante, $camposInfDps);

$restored = NfsePreparedDps::restore(
    $configuration,
    $xmlPersistido,
    $hashXmlPersistido,
    $fingerprintCertificadoPersistido,
    $hashPerfilPersistido,
);
```

Forneça os campos de `infDPS` na sequência do XSD selecionado. Os valores simples são strings, incluindo datas, códigos e decimais. Grupos repetíveis usam listas. A aplicação fornece ambiente, município, papel do emitente e certificado autorizado. O SDK confere a identidade com esse contexto e calcula o `Id` a partir de município, documento, série e número, preservando CNPJ alfanumérico. A prévia valida a estrutura. O artefato assinado usa XMLDSig RSA-SHA256. A restauração confere os bytes, o perfil, a identidade, o digest e o certificado selecionado. A aplicação controla autoridade, custódia e confiança da cadeia.

O [manifesto versionado](../resources/nfse/nacional/packages.json) registra o SHA-256 de cada XSD e o catálogo aplicável. Uma revisão posterior pode ser instalada em catálogo local provisionado pela aplicação, com hashes de todos os arquivos e referências relativas. O SDK exige a revisão explícita, mesmo quando dois pacotes declaram a mesma versão XML.

## Proveniência e correção de compatibilidade

| Artefato de origem | SHA-256 |
| --- | --- |
| ZIP de produção de 09/02 | `e7935cbd9470527c6cc32984c1b2263e614183bf0139ce2733eaaed2de9a8072` |
| ZIP de produção restrita de 24/11 | `1ca83c1a7929f6d5684c9a17700fe3d3a375e4ea12b7ccb832bfc369768902c0` |
| NT 009 v1.02 | `1f68683881d15ec09af01a786ed52861dad0af18d5878665d23d082a5f75a3b0` |
| Anexo VI v1.04.02 | `5c585d80f6c789bd0180131ae526829ced4a4833d89c7d0c323be8965c319697` |
| Anexo VII v1.03.00 | `95f30a44ee94adeea57fb92f3a0337b1e62fdc106f393e73894087889be9e5aa` |

No pacote da NT 004, o `TSSerieDPS` contém `^0{0,4}\d{1,5}$`, cujos delimitadores são literais para XML Schema. A cópia usada pelo SDK troca somente essa expressão por `[0-9]{1,5}`. O SHA-256 do `tiposSimples_v1.01.xsd` de origem é `830ea116c34d7310699e34b214b7214a65f7e5d3b1f09aeaa702f7e3f4283b17`. O ZIP original foi preservado fora do Git.

## Regressão com XML histórico

| Origem e formato | XMLs examinados | Válidos no XSD local da NT 004 | Válidos no XSD restrito de 24/11 |
| --- | ---: | ---: | ---: |
| Dev, DPS | 100 | 100 | 0 |
| Dev, NFS-e | 78 | 72 | 0 |
| Staging, DPS | 3.620 | 3.599 | 0 |
| Staging, NFS-e | 3.073 | 3.054 | 0 |

Foram executadas 13.742 validações estruturais em um contêiner sem rede e sem emissões. O pacote restrito falhou na sequência de elementos dos documentos históricos 1.01. Os testes sintéticos cobrem a geração e a assinatura de uma DPS para cada perfil, rejeição de alterações e ausência de troca implícita de revisão.
