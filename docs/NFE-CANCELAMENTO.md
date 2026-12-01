# Cancelamento NF-e com bytes e resultado próprios

Este contrato acrescenta preparação offline, restauração conferida e uma transmissão explícita do evento110111/modelo55, sequência1. A aplicação continua responsável por intenção idempotente, autoridade atual, capacidade normativa, certificado permitido, posse/fence, escrita exclusiva, persistência e conclusão do ledger. Não usa facade/global legado ou resultado de autorização da emissão para confirmar cancelamento.

## Pedido e preparação

`NFeCancellationRequest` recebe chave/checksum, ambiente1/2, protocolo de autorização, lote1–15caracteres numéricos, instante com offset e segundos e justificativa15–255caracteres. Preserva zeros, caracteres e offset: não gera lote/data, não trunca motivo e não converte sequência. O protocolo segue o tipo15/17dígitos do XSD instalado. Justificativa sem controles/XML ou espaços nas bordas; o XSD específico também precisa aceitar seus caracteres. O pedido e o interpretador preservam a forma/checksum alfanuméricos do NFePHP. A preparação alfanumérica permanece indisponível no schema instalado: tipos de chave/CNPJ permitem letras, mas `infEvento@Id` exige `ID[0-9]{52}`. A mesma restrição está no [schema publicado pelo projeto NFePHP](https://raw.githubusercontent.com/nfephp-org/sped-nfe/master/schemes/PL_010_V1.30/leiauteEventoCancNFe_v1.00.xsd), consultado nesta etapa. Essa inconsistência precisa de atualização/revisão do pacote de schemas; não há fallback, remoção de letras ou alteração de vendor. Outros modelos/eventos e contingência não são anunciados por esta entrada.

`NFeCancellationPreparer::prepare(configuration, material, at, request)` confere emitente/UF/ambiente/modelo e assina um único `infEvento`, com referência ao ID formado por tipo/chave/sequência. `at` é o instante explícito de validade do PFX; `request.occurredAt` é o instante congelado do evento. A aplicação verifica a relação temporal com o documento e as regras vigentes da jurisdição; o SDK não presume prazo universal de cancelamento.

A preparação não cria Tools/SOAP nem acessa rede. Usa DOM/text nodes para o motivo e assinatura RSA-SHA1/digestSHA1 com Enveloped/C14N inclusiva, coerentes com o contrato explícito existente. Verifica assinatura com certificado incorporado e XSDs locais `eventoCancNFe_v1.00.xsd`/`envEventoCancNFe_v1.00.xsd`. A seleção exige nome completo de schema instalado, sem alias/caminho externo. Verificação criptográfica não comprova ICP, revogação ou poderes do certificado; inclusive relação entre emitente, matriz/filial e PFX pertence à autorização do consumidor.

`NFePreparedCancellation::restore` confere novamente os fatos, versão1.00, evento110111/seq1, assinatura/digest/certificado/referência e lote. Preserva os bytes exatos; não repara XML ou reserializa evento assinado. `signedXml()` retorna o evento; `requestXml()` retorna o lote exato com esse evento, ambos distintos do XML de emissão. Hashes/fingerprint ficam disponíveis para vínculo durável. Limite65.536bytes para evento e lote completos,8192nós/profundidade32; sem declaraçãoXML, DTD/entidades, prefixos, comentários ou instruções de processamento no artefato preparado. JSON/debug ocultam pedido/XML; serialização de pedido/preparação é recusada.

```php
// Todos os argumentos vêm da aplicação autorizada, não de um DTO fiscal externo.
$request = new NFeCancellationRequest(
    $accessKey, $environment, $authorizationProtocol, $batchId, $eventAt, $justification,
);
$prepared = (new NFeCancellationPreparer)->prepare($configuration, $material, $at, $request);
// Persistir/conferir evento, lote/hashes e sua causa antes de qualquer transmissão.
$observation = (new NFeCancellationClient($runtime))->transmit(
    $configuration, $material, $at, $prepared, $authorizeAndCommitEventMarker,
);
```

## Borda de transporte

O cliente revalida configuração/schema/nome e fingerprint do material antes de criar o transporte. `OperationTools::cancelPrepared` aceita uma tentativa por objeto, inclusive se a primeira guarda vetou. Recusa contingência e seleciona somente `RecepcaoEvento`1.00/`NFeRecepcaoEvento4`/`nfeRecepcaoEvento` do mapa instalado. Usa o lote já assinado, sem chamar o método legado que reconstrói/trunca dados do evento.

Imediatamente antes de `SoapInterface::send`, confere hash dos bytes efetivos e chama a guarda obrigatória com `requestHash`. A guarda é código interno confiável: deve lançar exceção para negar, revalidar tenant/origem/licença/configuração/capacidade/posse e comparar o hash ao manifesto durável. Só retorna após commit do marcador de evento. Não manter transação SQL durante SOAP. A factory injetada faz apenas bootstrap, sem efeitos fiscais.

Erros locais/guarda antes do SOAP propagam; exceção posterior vira `unknown/cancellation_transport_outcome_unknown`, sem retry ou texto/URL/segredo do transporte. Se a guarda comitou e depois lançou exceção, o consumidor precisa reconhecer o marcador e reconciliar. Não há permissão implícita para retransmitir. Runtime limpa objetos/diretórios privados por operação.

`NFeCancellationObservation` retém os bytes exatos do SOAP, inclusive whitespace; não usa normalização legada. Hash/tamanho do retorno permanecem disponíveis quando corpo supera1MiB, mas o XML é descartado e o resultado é desconhecido. Timeout tem corpo/hash/tamanho nulos. O orçamento é posterior à recepção: não implementa limite de downloadHTTP. Bytes só saem por getter interno privilegiado; JSON/debug escondem XML/identidades/protocolo e serialização da observação é recusada.

## Interpretação e autoridade

`NFeCancellationInterpreter` valida `retEnvEventoCancNFe_v1.00.xsd`, payload direto ou SOAP1.1/1.2 em `Envelope/Body/nfeResultMsg` do serviço exato `NFeRecepcaoEvento4`. Seleciona somente esse corpo; Header não fornece fatos. Confere lote/UF/ambiente e exige um único evento com chave/tipo/sequência/UF/ambiente iguais aos esperados. Não usa busca recursiva ou aceita XML/DTO fornecido por cliente HTTP como prova de chamada do servidor.

| Condição | Interpretação própria do evento |
| --- | --- |
| Lote128 e evento135 ou155 com identidade/protocolo/data completos | `registered`, com protocolo do evento separado do protocolo de autorização |
| Evento222/501/580/594 com identidade conferida | `rejected`, apenas pedido de cancelamento; situação atual do documento exige reconciliação |
| Lote sem efeito individual,136 sem vínculo,573 duplicidade, código não mapeado ou identidade ambígua | `unknown`, exige reconciliação |
| XML inválido/DTD/entidades/PI/comentários, SOAP incorreto, protocolo/data ausentes ou corpo>1MiB | `unknown` |

Quando informado, `infEvento@Id` da resposta deve corresponder ao protocolo devolvido. O parser tem orçamento1MiB/8192nós/profundidade32, usa `LIBXML_NONET` e schema local explícito. Resultado/statusHTTP sozinho não atesta transporte confiável, assinatura opcional SEFAZ, ICP, validade normativa ou autoridade tenant. `registered` é interpretação de bytes; a aplicação persiste/reinterpreta evidência ligada à tentativa atual e só então pode projetar cancelamento. Nenhum DTO altera estoque, financeiro, cobrança ou ledger; esse efeito não existe neste SDK.

As distinções128/135/136 e a identidade do evento são baseadas na [parte geral do MOC de apoio SEFAZ-PR](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/NFe_NFCe/RecepcaoEventoGeral.html). O evento110111/seq1, justificativa e retorno155 estão descritos na [seção de cancelamento](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/NFe_NFCe/RecepcaoEventoCancelamento.html), consultadas em01/12/2026 UTC (30/11 no ambiente local). A documentação de apoio não substitui documentos oficiais/revisão por UF; o schema instalado é o contrato técnico testado, não autorização de produção.

## Verificação e integração pendente

`composer test:runtime` usa Signer/XSD/Tools reais, certificado/conteúdo sintéticos e SOAP simulado. Casos incluem motivo com escape/acentos e limites de caracteres, protocolo17, identidade alfanumérica na resposta/recusa da preparação pelo schema instalado, restauração/assinatura adulterada, namespaces/XXE/wrapping, respostas incompletas/duplicadas/sem vínculo, SOAP sombreado, veto, timeout sem retry, A/B/falha/A e limpeza de diretórios. Isso não comprova homologação externa ou confiança ICP.

A API local já adotou o SDK de envio e possui intenção/outbox/posse/marcador/observação/artefatos/projeção/recuperação e revisão causal próprios. Ainda precisa adotar e integrar duravelmente a consulta do evento descrita abaixo, além de disponibilizar API/publicador/worker/transporte operacional de cancelamento. Preservar estado autorizado diante de pedido/rejeição/falha de PDF/storage, não duplicar evento/cobrança e não presumir estornos são aceites do consumidor. Revisão normativa, liberação de capacidades, schema de preparação alfanumérica, limites de transporte, CI integral/release e demais modelos/eventos continuam pendentes. Este recorte não conclui os cards3411/3359.

## Consulta independente do evento retido

`NFeCancellationQueryClient::query(configuration, material, at, prepared, beforeQuery)` faz uma única consulta `consSitNFe`, usando `NFeConsultaProtocolo4`. Recebe o cancelamento assinado retido, material atual de consulta e guarda obrigatória imediatamente antes do SOAP. Não compara o certificado atual ao certificado histórico de assinatura: a aplicação autoriza o material de consulta atual. Não transmite evento, não consulta repetidamente e não autoriza retransmissão. Falha antes da guarda propaga; falha depois dela retorna `unknown/cancellation_query_transport_outcome_unknown`, sem mensagem do transporte.

`NFeCancellationQueryInterpreter` valida `retConsSitNFe_v4.00.xsd`, payload direto ou SOAP 1.1/1.2 do serviço exato. A consulta precisa referir chave, ambiente e UF esperados, com status geral 101/151. Isso sozinho não confirma o evento: exige um único evento 110111/sequência1 com pedido e retorno coerentes e versões1.00. O pedido retornado precisa coincidir, por C14N exclusivo, com o evento assinado já validado e retido pelo consumidor, incluindo assinatura e fatos congelados. Não aceita justificativa, protocolo de autorização, emitente, sequência ou assinatura diferentes. Namespace de SOAP herdado é preservado na extração e não altera os fatos comparados.

Exige registro135/155 com protocolo e instante válidos. Mantém protocolo do evento separado do protocolo de autorização e `batch_status=null`, porque a resposta consultada não é retorno de lote de eventos. Protocolos opcionais `protNFe`/`retCancNFe` não podem contradizer a prova selecionada; retorno legado sozinho não confirma este evento. Outros eventos da mesma chave/ambiente não são tratados como cancelamento. Aplica limites de1MiB,64eventos e árvore8192nós/profundidade32; bloqueia DTD/entidades, XML inválido e estruturas ambíguas. XML bruto continua retido sem normalização pelo `NFeCancellationObservation`, com as mesmas regras de hash/tamanho/redação/serialização do envio.

A distinção entre situação documental, protocolo e eventos acompanha a estrutura publicada para [NFeConsultaProtocolo no MOC online da SEFAZ-PR](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/NFe_NFCe/NFeConsultaProtocolo.html). O MOC online é apoio técnico; esta implementação ainda requer revisão normativa por ambiente/UF e homologação própria. A exigência do evento exato é o contrato de correlação deste runtime, não uma alegação de que status101/151 seja inválido fora dele.

A aplicação deve guardar causa/autoridade atuais, marca da consulta e evidência física antes de projetar estado. Resultado do SDK não concede autoridade tenant nem prova a origem do XML. Consulta deste contrato ainda precisa de integração durável na API, política de capacidade revisada, prova de confiança ICP/TLS, controle de downloadHTTP e homologação. Testes usam certificados e respostas sintéticos com assinatura/XSD/Tools reais e SOAP simulado; não enviam tráfego fiscal.

`composer analyse:runtime` verifica `src/Runtime` sem as exclusões de erros legados do PHPStan integral. O workflow executa testes e análise do Runtime antes da suíte Unit e conserva os checks integrais posteriores. A validação local desta consulta executou 67 testes Runtime/1199 assertions e análise do Runtime sem erros em PHP8.4.22, com rede desabilitada. A suíte Unit integral continua reprovada (479 testes,10erros,24falhas,4warnings,1deprecation,4skips,2risky nesta rodada) e PHPStan integral aponta8erros fora do Runtime. Isso não é aprovação integral do SDK ou release; compatibilidade PHP8.1/8.2 é verificada separadamente no CI.
