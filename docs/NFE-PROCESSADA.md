# NF-e autorizada como XML processado

`NFeProcessedEmission` monta `nfeProc` do modelo55 a partir de `NFePreparedEmission` e bytes físicos de uma resposta compatível. É uma operação local, sem PFX, assinatura nova, SOAP, storage, tenant ou projeção de estado.

Entradas explícitas:

- `fromSubmissionResponse($prepared, $response)` para `retEnviNFe`;
- `fromReceiptResponse($prepared, $response, $receipt)` para `retConsReciNFe`, exigindo o recibo original;
- `fromKeyResponse($prepared, $response)` para `retConsSitNFe`.

O interpretador existente deve reconhecer autorização100/150, chave/ambiente/digest exatos, protocolo não nulo/não zerado e instante. Aceite de lote, processamento pendente, rejeição, denegação, duplicidade, consulta inconclusiva e evento não produzem XML autorizado. O retorno síncrono permite um protocolo; no recibo, seleciona-se somente um protocolo do documento esperado entre os até50 admitidos no XSD. Duplicatas do documento esperado são recusadas.

A seleção reaproveita o leitor limitado a1MiB, caminhos diretos, XSD instalado e extração estrita de SOAP1.1/1.2 para o serviço correspondente. São aceitos prefixos de namespace no retorno. Não há procura recursiva de tags ou interpretação de mensagens de transporte. A interpretação por chave mantém as restrições anteriores para eventos/cancelamento: uma resposta fora desse contrato não é promovida a autorização por este gerador.

Os bytes da NF-e assinada são concatenados sem importar/serializar/reparar o documento. O protocolo selecionado usa C14N exclusiva. O resultado inteiro passa pelo XSD `procNFe_v4.00.xsd` do layout explícito e pela verificação de XMLDSig no contexto final, incluindo o digest e a impressão digital do assinante original. O leitor de preparação continua limitado a500000bytes e mantém sua proibição de prefixos. O leitor novo de `nfeProc` é distinto e limitado a1MiB. Namespace herdado que altere a assinatura é recusado.

`xml()` revela o arquivo; `sha256`, `protocol` e `receivedAt` identificam a representação. JSON/debug mostram apenas tipo, tamanho e hash; serialização é recusada. O objeto não comprova proveniência do provedor, confiança ICP, autoridade atual do usuário, correlação da chamada com a tentativa ou validade normativa. A aplicação deve obter os bytes pela observação persistida da própria chamada e conferir autorização atual, tenant, conclusão e causalidade antes/depois de I/O.

Este recorte não grava o arquivo nem disponibiliza rota na API. Persistência cifrada, download reautorizado, reparo, DANFE/PDF e validação funcional integral seguem na implementação da `vora-fiscal-api`/3359. A emissão autorizada não deve depender do sucesso da geração ou armazenamento de representações derivadas.

Validação local: Runtime107testes/1894assertivas, PHPStan dedicado, Composerstrict e Pint5. Certificados/documentos/retornos são sintéticos e o container não tem rede; a prova não representa homologação. A suíte Unit integral herdada permanece sob validação independente do Runtime; não há dispensa de CI ou release implícita.
