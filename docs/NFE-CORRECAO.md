# CC-e com runtime explícito

O contrato `NFeCorrectionRequest` representa o evento 110110 da NF-e55 com sequência explícita, ambiente, chave, lote, instante com offset e texto cumulativo. A sequência pertence ao consumidor persistente: o SDK não incrementa contador, escolhe lote ou cria horário implicitamente. O evento não substitui o snapshot autorizado nem muda o estado fiscal da nota.

O [MOC específico da CC-e](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/RecepcaoEventoCartaCorrecao.html), consultado em 01/12/2026, estabelece sequência1–20, texto15–1000 caracteres e rejeição para NFC-e. A correção mais recente reúne o conteúdo que deve continuar vigente. A aplicação precisa verificar a admissibilidade fiscal, inclusive restrições relativas ao imposto, às partes e às datas; validação de formato ou assinatura não demonstra essa admissibilidade.

## Preparação e envio

`NFeCorrectionPreparer::prepare(configuration, material, instant, request)` constrói e assina um único evento offline. Não usa o método legado `sefazCCe`, que pode normalizar/truncar o texto. A preparação preserva texto, sequência, lote, chave e horário, escapando metacaracteres XML sem alterá-los semanticamente. A condição de uso é a literal ASCII prevista no XSD instalado.

`NFePreparedCorrection::restore(configuration, signedXml, request)` valida o XSD CCe/envCCe, todos os fatos esperados, os algoritmos e referência XMLDSig, digest, assinatura e fingerprint. O XML e o envelope retidos mantêm SHA-256 próprios. O chamador deve persistir esses bytes antes do envio. JSON/debug ocultam texto e XML; pedido, preparação e observação recusam serialização.

`NFeCorrectionClient::transmit(configuration, material, instant, prepared, beforeSend)` exige material com o mesmo fingerprint da preparação. O runtime cria Tools/transporte/diretório temporário por operação e remove o diretório ao sair. A guarda obrigatória recebe o hash do payload efetivamente enviado imediatamente antes de um único SOAP. Ela deve reautorizar contexto/capacidade/posse atuais e confirmar a marca durável do envio; não use uma guarda vazia em produção.

Uma instância de OperationTools tenta no máximo um evento preparado, inclusive entre tipos diferentes. O cliente não usa a identidade do certificado como autorização de tenant: vínculo do PFX ao emitente, validade operacional, revogação, cadeia ICP, licença, permissões e correção legal são responsabilidades do consumidor. Nenhum contexto empresarial ou credencial deve ser transportado em jobs para substituir a origem persistida.

## Resultado e incerteza

O [processamento geral de eventos](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/RecepcaoEventoGeral.html) distingue processamento do lote, registro vinculado e registro sem vinculação. `NFeCorrectionInterpreter` valida retEnvCCe e exige lote/ambiente/UF/chave/tipo/sequência exatos, status135, protocolo e instante válidos para classificar `registered`. Não aplica à CC-e o status155 do cancelamento. Status136, duplicidade573, identidade divergente ou resposta ambígua permanecem `unknown`. As rejeições específicas580/594/784/203/240 classificam apenas a solicitação como `rejected`.

A classificação do SDK não altera documento, contador ou cobrança. `requiresReconciliation` também é verdadeiro para rejeição: ela não define o estado global da nota nem concede reuso automático de sequência. Depois da marca, timeout produz observação desconhecida sem repetição; a aplicação deve reter a evidência e reconciliar antes de decidir uma próxima ação.

O parser limita bytes, nós e profundidade e recusa DTD/entidades/wrapping. A observação conserva o corpo bruto até1MiB; acima disso conserva hash/tamanho e resultado desconhecido. Esse limite de retenção não limita sozinho o download na camada de transporte. O contrato de SOAP aceita somente o serviço/estrutura esperados.

## Limites e integração pendente

A suíte usa certificados, textos e respostas sintéticos com Signer/XSD/Tools reais e transporte simulado sem rede. Não demonstra homologação, admissibilidade jurídica de um texto ou produção habilitada. A condição alfanumérica é preservada no pedido, mas o Id do XSD instalado ainda impede preparar certos CNPJs alfanuméricos; não ampliar vendor/schema para contornar esse bloqueio.

A API ainda precisa de admissão de CC-e, alocação transacional de sequência por documento/tenant, capacidade revisada, guarda/captura/projeção/reconciliação próprias, artefatos, endpoints e worker. Resultado desconhecido não libera outra sequência automaticamente. O SDK da API permanece f07b481 até adoção explícita de uma revisão publicada e verificada. O card3412 e o escopo integral3359 continuam abertos.
