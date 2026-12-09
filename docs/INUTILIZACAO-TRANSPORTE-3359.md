# Cliente preparado e retorno de inutilização

Etapa de VF-07.06/#3413 sobre as preparaçõesPR28 e a política de dependênciasPR29. A combinação foi feita somente no checkout local. Os PRs anteriores e as instalaçõesAPI não foram mesclados ou promovidos.

`NFeInvalidationClient` confere contexto e fingerprint do PFX antes da factory. `OperationTools::invalidatePrepared` aceita uma tentativa por instância, exige contexto normal correspondente e o serviçoNFeInutilizacao4/4.00. Usa os bytes assinados e seu hash, sem reconstruir XML, escolher ano, consultar cadastros ou recortar justificativa. A guarda obrigatória recebe o hash exato imediatamente antes de uma chamadaSOAP. O chamador deve confirmar posse, exclusão da faixa e marcador durável na guarda; o SDK não concede autoridade tenant.

Uma recusa da guarda propaga sem chamarSOAP. Uma exceção após a guarda vira resultado desconhecido, sem repetição automática. O observador conserva os bytes originais, hash e tamanho; respostas acima do limite de interpretação conservam hash/tamanho e não são retidas comoXML ou tratadas como sucesso. Esse limite não afirma limitação de streaming no transporte.

O intérprete aceita payloadretInutNFe ou envelopeSOAP1.1/1.2 do serviço correto. Não procura resultados em headers, wrappers de outros serviços, DTD ou entidades. Código102 exige toda a identidade/faixa esperada, protocolo não vazio de15/17 dígitos e instante com offset. AssinaturaXML opcional, quando presente, tem digest/referência/assinatura verificados inclusive em rejeições. O chamador ainda deve estabelecer origem confiável e políticaICP; um certificado sintético usado em teste não prova autoridadeSEFAZ.

Códigos206/256/563, emissão100 e respostas ambíguas exigem reconciliação. Rejeições estruturais revistas são classificadas separadamente, mas também não liberam a faixa nem concedem reenvio. O recibo/durabilidade de estado naAPI permanece uma entrega necessária.

Fontes: [MOC7.0 AnexoI](https://www.confaz.fazenda.gov.br/legislacao/arquivo-manuais/moc7-anexo-i-leiaute-e-rv.pdf) para os códigos revisados; [NT2025.002-RTC1.36](https://www.nfe.fazenda.gov.br/portal/exibirArquivo.aspx?conteudo=bBbBVKSai3U%3D), páginas12–13, para os campos/protocolo da resposta e assinatura opcional. Hashes dos documentos e schemas em INUTILIZACAO-FONTES-3359.json. Isso não constitui matriz consolidada de conformidade vigente ou homologação externa.

Provas locais:10/185 dirigidos e129/2237 de runtime completo, mais análiseRuntime, sem rede. Incluem execuçãoA→B→A persistente com certificados/modelos/ambientes distintos e falhaB, bytes assinados e retornos brutos exatos, uma tentativa porTools, ausência deSOAP após veto, duplicidades, campos divergentes, resposta excedente e assinatura adulterada. A falha inicial de import na própria fixtureABA foi corrigida, sem enfraquecer o resultado desconhecido após a guarda; logs reprovados foram preservados.

Matriz adicionalNFePHP5.2.11: instalaçãoComposer própria,129/2237 e análiseRuntime passam; os outros56 pacotes do SDK permanecem nas mesmas versões/referências. A versãoNFePHP coincide com a composiçãoAPI; isso não equivale à adoção deste SDK naAPI nem à igualdade de todos os pacotes do produto.
