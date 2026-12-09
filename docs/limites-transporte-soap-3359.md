# Limites do transporte SOAP — 3359 / VF-04.04

O transporte da fonte 4326b0a66d5e3fbb7aa491d7d7a04782decc770f limita o corpo a
1 MiB e os cabeçalhos acumulados a 64 KiB, antes de anexar bytes aos buffers.
Callbacks independentes de corpo e cabeçalhos abortam a transferência ao exceder
o orçamento. Não depende de Content-Length; cobre chunked, encerramento da
conexão, respostas intermediárias e trailers. WSDL usa a mesma fronteira.
Os limites são inclusivos; respostas parciais/inválidas não ficam nas propriedades
públicas. Não se retém hash de uma resposta inteira que não foi recebida.

O timeout configurado agora limita a transferência completa, incluindo conexão,
sem os 20 segundos adicionais anteriores. O padrão da API de 15 segundos passa
a significar até 15 segundos por troca HTTPS. Isto não demonstra limite temporal
da operação fiscal inteira, do processo, de vários exchanges ou do lease da fila.
Callbacks seguem os contratos oficiais de
[corpo](https://curl.se/libcurl/c/CURLOPT_WRITEFUNCTION.html),
[cabeçalhos](https://curl.se/libcurl/c/CURLOPT_HEADERFUNCTION.html) e
[timeout](https://curl.se/libcurl/c/CURLOPT_TIMEOUT.html).

## Incompatibilidade encontrada pela prova real

O NFePHP instalado fornece urlAction entre aspas; o transporte anterior rejeitava
esse formato antes de I/O. Aceita-se uma única dupla externa, seguida da mesma
validação estrita do conteúdo. Aspas internas, barras invertidas, controles e
espaços continuam recusados antes da criação de chaves temporárias. Os headers
SOAP 1.1 e 1.2 são construídos uma única vez com o valor validado.

## Evidências

Contraprova 77f4acf: 5 testes, 24 assertivas, 4 falhas, exit 1. Corpo no limite
passava; corpo/cabeçalhos/WSDL excessivos e resposta após o prazo eram aceitos.
A primeira prova integrada encontrou a ação entre aspas: o resultado era unknown,
mas não havia captura HTTP. A assertiva explícita de recebimento evitou aceitar
essa falha pré-envio como evidência de timeout após envio. A correção permite
capturar o lote assinado real, mudando somente o destino para loopback.

Fonte final 4326b0a: Runtime 147 testes / 2.444 assertivas, exit 0, PHP 8.4.22,
PHPUnit 10.5.63, vendor genuíno instalado por Composer a partir do lock rastreado.
TLS é real, com CA/servidor/certificados privados sintéticos e rede externa
bloqueada. O servidor responde fixtures; não é SEFAZ. A prova integrada exercita
NFeEmissionClient, preparação/assinatura e guarda antes de uma única chamada:
excesso e timeout retornam transport_outcome_unknown, sem XML/hash/tamanho
completo; uma operação explícita seguinte recebe autorização sintética e mantém
os bytes/hash. Diretórios privados são removidos ao terminar. A matriz existente
A/B/A e mTLS continua no Runtime. Nenhum retry ou conclusão do ledger é adicionado.

Composer strict e Pint dos 3 arquivos passam. PHPStan Runtime passa com 512 MiB;
a primeira execução sem aumento explícito falhou por limite de memória e não é
registrada como aprovação. Archives por commit, hashes, stdout, inspect e diff
foram preservados antes de remover contêineres próprios terminais.

## Pendências

Esta entrega pertence ao SDK. A adoção e regressão no consumidor vora-fiscal-api
precisam ser registradas separadamente; não se altera vendor instalado à mão.
CI remoto, homologação externa, confiança ICP/CRL, carga/SLO, fencing externo e
aceite integral 3359 permanecem pendentes. Não houve transmissão fiscal/webhook,
ativação de piloto/worker/scheduler, merge, tag ou release.
