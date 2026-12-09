# Consulta explícita da CC-e

`NFeCorrectionQueryRequest` reúne o evento assinado retido (`NFePreparedCorrection`), a identidade da NF-e original (`NFeExpectedDocument`, com chave/ambiente/digest) e seu protocolo de autorização. Construtor recusa identidade cruzada ou protocolo inválido; JSON/debug ocultam identidade, protocolo, texto e XML, e a serialização é recusada.

`NFeCorrectionQueryClient::query` recebe configuração, PFX atual, instante, pedido e guarda obrigatória. Executa somente consulta por chave. O hash entregue à guarda corresponde aos bytes efetivos de `consSitNFe`, e não ao envelope assinado da CC-e. O consumidor precisa persistir sua própria marca e revalidar origem/tenant/configuração/capacidade/posse antes de retornar da guarda. PFX atual pode ser renovado; nenhum PFX antigo é reconstruído para ler um evento retido. Timeout é desconhecido e não provoca retry ou envio de evento.

O interpretador valida `retConsSitNFe` e aceita como registro apenas o evento110110 da sequência exata1–20, com retorno135, protocolo/instante íntegros e cópia canônica do XML assinado original. Assinatura/texto diferentes, duplicidade do candidato,155/136/573/rejeição, ausência do evento ou qualquer divergência de identidade não confirmam. Outras sequências ou tipos não substituem o candidato. Há limites1MiB/64eventos e fronteira XML/SOAP sem DTD, entidades externas ou schema do chamador.

Status geral100/150 exige o protocolo de autorização da nota com chave/ambiente/digest/protocolo esperados. Em101/151, uma CC-e já registrada pode ser evidência histórica, sem reverter o cancelamento da nota. Se o protocolo de autorização vier nesse retorno, também precisa coincidir. Cancelamento legado não serve de confirmação da CC-e: seu protocolo continua independente do protocolo do evento110110.

O resultado classifica bytes da consulta; não atesta origem TLS/transporte, cadeia ICP/revogação, suporte normativo, autoridade atual ou estado de ledger. Confirmação persistida, resolução de fatos contraditórios, progressão cumulativa e efeitos em estoque/financeiro pertencem ao consumidor. A API ainda precisa de adoção do novo commit e de intenção/marca/captura/posse próprias da consulta. Nenhum gate operacional é habilitado pelo SDK.

Validação usa dados/PFX/respostas sintéticos, Signer/XSD/Tools reais e SOAP simulado, sem homologação ou tráfego fiscal. O CI integral e releases continuam obrigatórios; testes Runtime não dispensam a suíte Unit.

Fontes primárias de leiaute e semântica: [NFeConsultaProtocolo](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/NFeConsultaProtocolo.html) e [Carta de Correção](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/RecepcaoEventoCartaCorrecao.html), consultadas em01/12/2026 (MOC até NT2026.008v1.01). Esta referência não constitui aprovação normativa ou prova de homologação.
