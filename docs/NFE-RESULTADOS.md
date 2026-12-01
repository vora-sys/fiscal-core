# Retornos tipados de autorização e recibo

`Runtime\NFeResponseInterpreter` lê `retEnviNFe` e `retConsReciNFe`4.00. A identidade esperada (`NFeExpectedDocument`) vem do documento preparado pelo consumidor: chave válida55/65, ambiente explícito1/2 e `DigestValue`SHA1 canônico de20bytes. Chave da resposta nunca substitui identidade esperada. O digest deve ser extraído da assinatura do documento original, não inventado pelo consumidor.

O parser não usa `SefazResponseParser`/busca recursiva ou aliases legados. Aceita payload na raiz ou envelope SOAP1.1/1.2 com caminho direto `Envelope/Body/nfeResultMsg/ret...` e namespace do serviço4 exato. SOAPFault, raiz/namespace/versão incorretos, tags duplicadas, wrappers extras e protocolos ambíguos resultam em `unknown`. Header SOAP não fornece campos documentais. Não interpreta XML escapado em texto nem envelopes de versões antigas.

Valida o payload contra XSD local do schema completo explicitamente selecionado e instalado no NFePHP. Limites:1MiB,8192nós e profundidade32. DTD, entidades e instruções de processamento são recusados; parsing com `LIBXML_NONET`, sem expansão de entidades ou resolução externa. O limite é do parser após receber a string: não limita o download HTTP do transporte padrão. Esse orçamento de transporte ainda precisa ser implementado antes do adapter de emissão em produção.

| Resposta | Resultado |
| --- | --- |
| Lote103 com recibo15dígitos e sem protocolo | `accepted`, ainda sem autorização documental |
| Consulta105 com recibo esperado e sem protocolo | `pending` |
| Lote104 com exatamente um protocolo da chave/ambiente esperados,100/150, número de protocolo15/17dígitos e digest correspondente | `authorized` |
| Mesmo vínculo,110 e número de protocolo | `denied`, distinto de rejeição |
| Código explícito da tabela4.2, sem indicação de estado existente/incerto | `rejected`, com escopo `request` ou `document` |
| Duplicidade204/539, denegada205, numeração inutilizada206, cancelada218, aguardando635, erro999, protocolo incompleto, divergências ou código não mapeado | `unknown`, requer reconciliação |

No lote processado, a consulta pode conter até50protocolos; somente a chave esperada é selecionada e duplicação dessa chave bloqueia. Os `cStat` de lote e documento ficam separados. `nRec` não vira `nProt`. Rejeição de uma requisição não conclui o estado do documento: `requiresReconciliation()` também retorna verdadeiro para esse escopo. `xMotivo`, XML bruto, chave e digest não são copiados para o resultado/log JSON. A classe não procura um texto como “Autorizado” para decidir o estado. HTTP200 isoladamente não comprova resultado fiscal.

A tabela de rejeições tem694códigos únicos, capturados de699linhas da tabela4.2 da [página oficial de apoio ao MOC da SEFAZ-PR](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/RegrasDeValida%C3%A7%C3%A3o.html) em30/11/2026. Metadados, SHA256 e duplicatas estão em `NFE-RESULTADOS-FONTE.json`; o HTML original não é embarcado no pacote. O mapeamento é explícito/versionado, sem download em runtime e sem inferir intervalos. A tabela atual classifica302/303 como rejeições;301 não está na tabela capturada e fica desconhecido. Isso não é um codec para reinterpretar eventos históricos conforme regras antigas. Novos códigos, inclusive de4dígitos não presentes nessa captura, exigem atualização revisada; não se presume classificação por formato.

Fontes de semântica e leiaute: [NFeAutorizacao](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/NFeAutorizacao.html), [NFeRetAutorizacao](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/NFeRetAutorizacao.html) e XSDs da dependência instalada. A disponibilidade desses schemas e a validação estrutural não comprovam a versão normativa exigida por determinada UF/ambiente nem homologação.

## Consulta estreita com runtime explícito

`NFeReceiptClient::query(configuration, certificate, at, expected, receipt)` executa uma única chamada real a `Tools::sefazConsultaRecibo`. Antes de abrir PFX/transporte confere chave/emitente/UF/modelo/ambiente da configuração, modelo55 e recibo de15dígitos. Não oferece emissão, cancelamento, impressão ou operações genéricas. NFC-e não recebe consulta assíncrona presumida.

O runtime cria Tools/SOAP/certificado por operação e remove seu diretório privado em `finally`. Erro anterior à chamada continua sendo exceção; falha do transporte depois da guarda vira `unknown/transport_outcome_unknown`, sem reter mensagem/URL/segredo da exceção. Nenhuma chamada faz retry automático. A aplicação decide autorização, agendamento, timeouts compatíveis com lease, reconciliação e persistência.

`observe` conserva também evidência bruta limitada e permite guarda na borda do SOAP; `NFeKeyClient` fornece consulta por chave preparada para timeout sem recibo. Contrato e limites em [NFE-CONSULTA-RECUPERACAO.md](NFE-CONSULTA-RECUPERACAO.md).

```php
$client = new NFeReceiptClient(new NFeRuntime(new CurlSoapTransportFactory(30)));
$result = $client->query($configuration, $material, $at, $expected, $receipt);
```

Os nomes do exemplo pertencem a `sabbajohn\FiscalCore\Runtime`. Configuração, material e identidade são obtidos de uma operação autorizada, não de campos livres de uma chamada externa.

`NFeOperationResult` é interpretação de XML fornecido ao SDK, não prova de transporte TLS confiável, verificação criptográfica da assinatura opcional SEFAZ ou autoridade de tenant. Não deve ser aceito por HTTP como autorização para concluir ledger. Nenhum resultado concede permissão de retransmissão. A aplicação ainda precisa preservar XML/evidência sob acesso próprio, verificar identidade/posse/origem atuais e persistir observação/conclusão com causalidade e idempotência.

## Verificação

`composer test:runtime`, sem rede, usa o NFePHP instalado. Testes cobrem envelopes/caminhos, XSD, códigos por operação, recibos, protocolos15/17, chave/digest/ambiente, duplicidade, limites, ausência de entidades, A/B/A e Tools real com transporte simulado. O cliente de consulta é exercitado em A/B/A com sucesso/falha/sucesso, uma chamada por execução e limpeza dos diretórios. Certificados e XML são sintéticos. Não foi feita consulta/transmissão SEFAZ ou homologação externa. O pacote mantém a suíte legada e suas falhas anteriores; este recorte não conclui os aceites integrais do pacote ou da plataforma.
