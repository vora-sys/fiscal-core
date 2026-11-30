# Preparação offline e envio de NF-e com guarda

O caminho explícito separa `NFeEmissionPreparer::prepare` de `NFeEmissionClient::transmit`. O primeiro recebe XML não assinado e não cria Tools/SOAP ou faz I/O de rede. O segundo aceita somente `NFePreparedEmission` validada e exige callback de autorização/marcador antes do transporte. Não usa construtor legado, singleton, ambiente global, cálculo com float ou default de identidade/lote/data.

## Preparação

Argumentos explícitos: configuração, PFX, instante de validade, XML, chave reservada, lote de1–15dígitos e indicador síncrono booleano. A aplicação fornece identidade/data oriundas de documento autorizado. O SDK não reserva número ou gera chave/lote aleatórios.

Esta capacidade cobre um documento modelo55 em emissão normal (`tpEmis=1`). NFC-e/QR/CSC, NFS-e e contingência têm capacidades próprias pendentes. Confere chave/checksum, CNPJ/CPF, UF, modelo, série, número, código/DV, ano/mês, ambiente e nome do emitente. Estrutura por caminhos diretos; wrappers, duplicação de `infNFe` e grupos de outro modelo são recusados.

XML UTF-8 com namespace padrão NF-e, sem prefixos, DTD, entidades, comentários ou instruções de processamento. Não recebe arquivo/URL. Limites:500.000bytes,50.000nós, profundidade32. O orçamento de500.000bytes também cobre o lote completo; é margem explícita sob o limite nominal de500KB do serviço.

Assina `infNFe` com referência à chave esperada, RSA-SHA1, digestSHA1, transforms Enveloped/C14N e canonicalização inclusiva correspondente ao algoritmo declarado. Confere XSD local de NF-e e lote, digest e assinatura com o certificado incorporado. Política técnica baseada nas seções4.2.1/4.2.4 do [MOC de apoio SEFAZ-PR](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/VisaoGeral.html), consultadas em30/11/2026. Schema ausente não é sucesso. Isso não comprova confiança ICP/revogação, poderes, credenciamento ou validade normativa dos tributos por UF/data.

`NFePreparedEmission::restore` refaz essas verificações sem corrigir campos após assinatura. Retém exatamente a string fornecida. O payload preparado é elemento `NFe` sem declaraçãoXML, pois será incorporado ao lote. O padrão `<?xml` é recusado nessa string: NFePHP o removeria inclusive de texto/CDATA. Declaração de arquivo externo deve ser tratada antes dessa fronteira, com representação/hashes explícitos no consumidor.

O objeto fixa identidade, schema, lote/modo, fingerprint, hash do XML e hash do lote exato. XML é acessado por `signedXml()`; debug/JSON mostram metadados limitados e serialização PHP é recusada. Não é artefato durável ou autoridade de tenant. A fixture é sintética: schema válido não aprova seus tributos.

## Transmissão

O cliente confere identidade/schema/nome da configuração e fingerprint do certificado preparado. PFX/bootstrap acontecem antes da guarda; a factory de transporte deve fazer somente bootstrap, sem efeitos fiscais. Tools/SOAP/certificado são criados por operação e limpos pelo runtime.

`OperationTools::submitPrepared` permite uma tentativa por instância. NFePHP monta/valida o lote. Imediatamente antes de `SoapInterface::send`, o SDK compara bytes/parâmetros ao hash preparado e chama a guarda. Contingência que reescrever XML é recusada antes do marcador. O envio preparado preserva o retorno SOAP sem a normalização de whitespace/encoding do caminho legado, aplicando o limite do parser aos bytes recebidos.

A guarda deve **lançar exceção** para negar. A aplicação revalida origem/tenant/licença, configuração/certificado/regras, posse/fence, escritor, identidade e hashes do artefato; registra o marcador atomicamente em transação curta e retorna somente após commit. Resposta booleana não é contrato de autorização. Não manter transação/locks durante I/O.

`NFeEmissionClient` entrega à guarda um argumento string `requestHash`: o SHA-256 do lote que `OperationTools` acabou de conferir contra os bytes efetivos. Um consumidor que vincula manifesto deve comparar esse argumento ao hash durável, além de conferir seu objeto preparado. Isso recusa uma troca acidental entre o payload do cliente e um callback montado para outro lote. Closures PHP anteriores sem parâmetros continuam podendo ignorar o argumento; guardas de manifesto devem exigi-lo. Não é um hash fornecido por cliente HTTP.

```php
// Tipos em sabbajohn\FiscalCore\Runtime; argumentos fornecidos pela aplicação autorizada.
$prepared = (new NFeEmissionPreparer)->prepare(
    $configuration, $material, $at, $unsignedXml, $reservedKey, $batchId, true,
);
// Persistir/conferir artefato e identidade no consumidor antes do envio.
$observation = (new NFeEmissionClient($runtime))->transmit(
    $configuration, $material, $at, $prepared, $authorizeAndCommitSendMarker,
);
```

Falha local/guarda antes de SOAP propaga. Exceção depois da guarda vira `unknown/transport_outcome_unknown`, sem mensagem/URL/segredo e sem retry. Se a guarda persistiu marcador e depois lançou exceção, o consumidor reconhece o marcador durável e reconcilia; SDK não conhece o commit do banco externo.

`NFeSubmissionResult` expõe resultado tipado, hash/tamanho do retorno e bytes por `responseXml()` até1MiB. Resposta maior não é autorizada/retida no DTO, mas mantém hash/tamanho. Cabeçalhos/statusHTTP não estão nesse artefato do corpo SOAP. O limite ocorre após receber a string; limite de downloadHTTP e política de timeout/lease continuam pendentes. Debug/JSON ocultam XML e serialização PHP é recusada.

DTO é interpretação/observação, não prova de tenant, origem TLS confiável ou assinatura opcional SEFAZ. A aplicação persiste evidência ligada à tentativa/snapshot e conclui com idempotência/causalidade, incluindo respostas tardias/reconciliação. Não aceitar DTO externo por HTTP como autorização. Nenhum método concede permissão de repetir envio após timeout.

## Verificação

`composer test:runtime`, sem rede, usa XSD/Signer/Tools reais e certificados sintéticos. Preparação: assinatura/schema/hashes estáveis, restauração/adulteração, identidade, namespace e limites. Envio com SOAP simulado: bootstrap→guarda→SOAP, veto sem I/O, timeout após marcador, A/B/A, bytes sem normalização, resposta grande com whitespace, certificado/configuração divergentes, tentativa única por Tools e recusa de contingência automática. Ligação ao ledger/API e homologação externa permanecem pendentes.
