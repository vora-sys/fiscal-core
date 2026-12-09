# XML processado da CC-e

`NFeProcessedCorrection` exporta offline o `procEventoNFe` de uma correção registrada. A entrada é uma `NFePreparedCorrection` com assinatura já verificada e o corpo físico do retorno. `fromEventResponse` usa o retorno de recepção do evento; `fromQueryResponse` exige `NFeCorrectionQueryRequest`, incluindo evento assinado retido, identidade/digest da nota e protocolo original de autorização.

Os interpretadores existentes revalidam identidade, ambiente, tipo110110, sequência e registro135 com protocolo/data completos. Rejeição,136,155, duplicidade573, consulta ambígua, assinatura diferente ou autorização divergente não geram exportação confirmada. Em consulta com vários eventos, somente o retorno correspondente à sequência e identidade esperadas é selecionado.

A montagem conserva os bytes exatos do evento assinado e serializa somente o retorno selecionado com canonicalização exclusiva, removendo namespaces SOAP não utilizados. O resultado passa pelo schema instalado `procCCeNFe_v1.00.xsd` e pela verificação de assinatura/digest/fingerprint novamente no contexto processado. A API não recebe caminho de schema ou arquivo arbitrário. O limite de resposta e saída é1MiB; DTD, entidades e estruturas excessivas são recusados na fronteira XML existente.

O objeto disponibiliza `xml()`, hashSHA256, protocolo e instante de registro. JSON/debug revelam somente tipo, hash e tamanho; serialização PHP é recusada. Não há certificado privado, transporte, consulta, retransmissão, fila, armazenamento ou alteração de estado nesta operação.

O consumidor continua responsável por provar a origem da evidência, o vínculo com a conclusão/registro persistidos, a autoridade de leitura atual e a retenção cifrada do artefato. Interpretar um corpo fornecido pelo chamador não comprova origem SEFAZ, homologação ou legalidade do texto da correção. O retorno bruto, o evento assinado e o XML processado são artefatos distintos. Este contrato não produz PDF nem DANFE da nota.

Retornos que usam prefixos de namespace NF-e também podem compor o XML processado. A leitura desse resultado tem raiz fixa `procEventoNFe` e mantém os limites e bloqueios de DTD/entidades. O schema final e a assinatura do evento continuam verificados. Essa política de saída não altera a rejeição de prefixos pelos leitores de pedidos assinados. O evento assinado retido não é prefixado nem reassinado.
