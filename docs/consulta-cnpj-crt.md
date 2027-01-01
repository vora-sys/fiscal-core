# Consulta pública de CNPJ: evidência de CRT

`classificacao_crt` é aditivo ao resultado de consulta pública. Não altera os campos
legados `opcao_pelo_simples`/`opcao_pelo_mei` (inclusive seus fallbacks históricos).
Consumidores novos devem usar a evidência produzida **antes** de normalizar ausências
como falso:

- `crt`: 1, 3, 4 ou nulo. CRT 2 nunca é inferido da consulta pública de Simples/MEI.
- `status`: `sugerido`, `indeterminado`, `conflitante`.
- `fonte`: identificação retornada pelo adaptador, ou nulo quando desconhecida.
- `observado_em`: instante ISO 8601 da consulta, não data de atualização do dado.
- `fonte_atualizado_em`: data de atualização informada pela própria fonte, ou nulo.
- `optante_simples` e `optante_mei`: booleanos explícitos ou nulo; jamais supor que
  ausência de informação significa não opção.
- `requer_confirmacao`: sempre verdadeiro; `motivo`: condição de revisão.

A sugestão de CRT 1 requer Simples=true/MEI=false e revisão do sublimite de ICMS;
CRT 4 requer MEI=true sem Simples=false contraditório; CRT 3 requer ambos false.
Datas conflitantes e atualização conhecida anterior ao exercício corrente/evento
vigente não geram indicação. Fontes sem timestamp não são declaradas atualizadas.
A situação do Simples não revela modalidade de apuração do IRPJ/CSLL; não inferir
Lucro Real ou Presumido. Não persistir automaticamente sugestão como declaração nem
habilitar emissão. Para CRT, ver [NT 2024.001](https://www.nfe.fazenda.gov.br/Portal/exibirArquivo.aspx?AspxAutoDetectCookieSupport=1&conteudo=kIiniiSkpKc%3D).

## Consulta pública e fontes oficiais

A [Consulta Optantes da Receita Federal](https://www8.receita.fazenda.gov.br/SIMPLESNACIONAL/)
é a referência para confirmação manual da situação atual. Não foi identificado um
contrato oficial de API pública anônima para automatizar esse formulário. Não
raspar rotas internas nem contornar mecanismos de segurança. A API
[Conecta gov.br](https://www.gov.br/conecta/catalogo/apis/consulta-cnpj/) é destinada
a órgãos públicos aderentes, com chaves e regras de rede. Para empresas privadas,
a [Consulta CNPJ do Serpro](https://www.gov.br/pt-br/servicos/obter-solucao-de-consulta-de-dados-do-cadastro-nacional-de-pessoas-juridicas-cnpj)
oferece dados de Simples/SIMEI no pacote QSA, mediante contratação e e-CNPJ;
não é dependência desta consulta pública.

## Evolução possível: evidência autorizada de apuração

Um conector separado e opcional poderá consultar apuração MIT/ECF por meio da
[Integra Contador da Serpro — Consultar apuração MIT](https://apicenter.estaleiro.serpro.gov.br/documentacao/api-integra-contador/pt/solucoes/integra-dctfweb/mit/servicos/consultar_apuracao/).
Isso exige autorização do contribuinte/representante (certificado e procuração,
quando aplicáveis) e contrato/credenciais API apropriados. Registrar fonte, período
da apuração e data da consulta, sem transformar declaração histórica em decisão
atual. O uso do certificado já cadastrado, contratação, consultas privadas e emissão
não fazem parte desta melhoria de consulta pública.
