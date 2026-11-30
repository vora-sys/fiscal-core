# Runtime explícito NF-e/NFC-e

O namespace `sabbajohn\FiscalCore\Runtime` oferece uma entrada independente de `ConfigManager`, `CertificateManager` e das facades legadas. Cada `execute` recebe configuração completa, material PFX já obtido pelo consumidor e instante de validação. Não busca certificado em caminho/ambiente, não carrega `.env`, não chama OpenSSL por subprocesso e não seleciona produção ou schema por omissão.

```php
$runtime = new NFeRuntime(new CurlSoapTransportFactory(timeoutSeconds: 30));
$configuration = new NFeConfiguration(
    document: $documentoValidado,
    legalName: $razaoSocial,
    uf: $uf,
    environment: $ambienteAutorizado, // 1 ou 2, explicitamente
    model: 55,
    schema: $schemaCompletoAprovado, // instalado e validado para a operação
    xmlVersion: '4.00',
);
$material = new PfxMaterial(new SecretValue($bytes), new SecretValue($senha));
$result = $runtime->execute($configuration, $material, $agora, function (OperationTools $tools) {
    // Chamar somente a operação autorizada e devolver um resultado sanitizado.
    // Não reter Tools, SOAP, certificado ou configuração para outra execução.
});
```

Os nomes do exemplo pertencem ao namespace Runtime. Para NFC-e, CSC, identificador e versão QR (`200`/`300`) também são obrigatórios. O SDK verifica estrutura e disponibilidade do schema; a aplicação deve aprovar a versão pelas notas técnicas e regras vigentes no ambiente. Disponibilidade no pacote não comprova homologação.

O parser usa PKCS#12/OpenSSL em memória, verifica correspondência da chave e validade no instante recebido. Não comprova confiança ICP, revogação, vínculo da empresa ou poderes de representação. Essas verificações e a revalidação da licença/credencial antes do envio pertencem à aplicação. Não usar o documento de configuração como prova de autorização.

O transporte padrão verifica TLS, desliga debug e cifra o arquivo temporário da chave. Cada execução cria diretório aleatório com permissão 0700 e o remove em `finally`, inclusive na falha do transporte. Links simbólicos são removidos sem seguir o destino. A aplicação ainda precisa tratar resíduos de processos mortos à força e assegurar que outros processos não compartilhem o mesmo usuário ou volume de segredos em produção.

Os objetos de segredo e Tools recusam serialização PHP; debug e JSON de Tools são ocultados. Chamadas explícitas de leitura e introspecção continuam sendo operações privilegiadas do processo. Não registrar argumentos, exceções integrais de terceiros, XML sensível ou retornos brutos de transporte. Filas recebem referências autorizáveis, nunca estes objetos. O callback é código confiável da aplicação.

Erros de inicialização têm mensagem fixa e não encadeiam a exceção que pode conter segredo. Erros da operação propagam para o adapter do consumidor decidir entre falha definitiva e resultado desconhecido. O runtime não faz retry automático, não concede autoridade e não implementa numeração, idempotência, ledger, outbox ou fencing. O cliente estreito `NFeReceiptClient` e o interpretador de autorização/recibo têm contrato separado em [NFE-RESULTADOS.md](NFE-RESULTADOS.md). A preparação offline e o envio com guarda obrigatória estão em [NFE-PREPARACAO-ENVIO.md](NFE-PREPARACAO-ENVIO.md).

Validação local: `composer test:runtime`, sem rede e com certificados sintéticos. A suíte cobre A/B/A, assinatura com chaves distintas, dois processos simultâneos, falha seguida de outra empresa, esquema ausente, validade, ausência de CSC, ocultação/serialização e limpeza. As entradas legadas permanecem disponíveis e sua suíte possui falhas anteriores a esta alteração; isso não equivale a aceite integral do pacote nem a transmissão fiscal homologada.
