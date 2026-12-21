# Subtitle Collector

Projeto separado do painel e do banco de inventário.

## Estratégia

A arquitetura permanece API-first para provedores que oferecem API oficial. Playwright é usado para automação de navegador quando a fonte e seus termos permitem.

## Playwright

Dependências:
```bash
npm install
```

O projeto usa o Google Chrome instalado no sistema por padrão (`CHROME_BIN` pode apontar para outro binário).

### Download pontual de uma temporada

```bash
node src/download-season.js <pagina-da-temporada> <diretorio-de-saida>
```

A automação abre a página no Chromium, preserva a sessão/cookies da página e aciona o link de download. O script não faz scraping em massa nem tenta contornar autenticação, CAPTCHA ou bloqueios.

## Prova de conceito executada

Friends, temporada 1, via TVSubtitles.net:
- Página: https://www.tvsubtitles.net/subtitle-65-1-en.html
- Pacote: 24 legendas em inglês.
- Download realizado pelo Playwright e importação no catálogo com SHA-256.
- O importador é `../import-season-archive.php`.

Outros provedores (OpenSubtitles, SUBDL e Wyzie) serão integrados por suas APIs documentadas; não é necessário Playwright para chamadas REST.

### Download sequencial de temporadas

```bash
node src/download-series.js <series-slug> '<url-com-{season}>' <primeira-temporada> <ultima-temporada>
```

Exemplo para Friends no TVSubtitles:

```bash
node src/download-series.js friends 'https://www.tvsubtitles.net/subtitle-65-{season}-en.html' 1 10
```

O script processa uma temporada por vez, importa cada pacote no catálogo e só então passa à seguinte. Entre visitas efetivas ao provedor, aguarda um intervalo aleatório conservador de 1–2 minutos mais 1–59 segundos (61–179 segundos). Pacotes já existentes localmente não geram visita nem espera. Pacotes já existentes localmente são reutilizados sem nova visita ao provedor. A importação preserva a URL e o identificador específicos da temporada.

Se a navegação retornar HTTP 429 ou 503, o processo é interrompido e registra o cabeçalho Retry-After, quando fornecido. Outros erros HTTP também interrompem a sequência; não há repetição automática nem tentativa de contornar bloqueios. O intervalo entre temporadas não substitui eventuais limites de frequência do provedor durante o download.
## Coleta sequencial via SUBDL

A chave gratuita fica fora do repositório, em `../api-key-free.txt` (na raiz de `hard_english`), contendo somente a chave em uma linha. O script não imprime nem grava a chave nos logs.

Execução a partir da raiz do repositório:

```bash
node corpus/collector/src/download-subdl-catalog.js
```

A fila retoma a partir de The Simpsons, temporada 6, e segue pelas demais séries cadastradas no catálogo. Friends fica fora desta retomada porque sua fila anterior já foi processada.

- Uma consulta de temporada por vez, usando a API oficial SUBDL.
- Apenas pacotes de temporada completa em inglês são baixados; temporadas sem pacote são registradas no log e ignoradas, sem busca agressiva por arquivos individuais.
- Pausa fixa de 10 segundos entre temporadas.
- Limite local persistente de 2.000 consultas por dia UTC.
- Limite adicional de 250 downloads por dia para manter margem abaixo do limite anônimo de downloads documentado pelo provedor.
- Contadores diários em `corpus/collector/subdl-usage.json`; o arquivo é ignorado pelo Git.
- ZIPs e metadados em `corpus/downloads-subdl/`, também ignorados pelo Git.
- Temporadas já completas no catálogo são ignoradas. Pacotes locais existentes são reutilizados.
- HTTP 429, 503, erros de rede, falha de validação do ZIP ou erro de importação interrompem a fila. Não há retry automático.
- O importador mantém a proveniência `subdl.com`, mapeia nomes de arquivos pelos metadados `unpack_files` e usa SHA-256 para deduplicação.

O limite de 2.000 refere-se às consultas da API; o limite de downloads é controlado separadamente.

Prévia da fila sem fazer consultas:

```bash
node corpus/collector/src/download-subdl-catalog.js --dry-run
```

Para executar somente as primeiras temporadas como teste:

```bash
node corpus/collector/src/download-subdl-catalog.js --max-seasons=1
```

Para acompanhar a execução completa em segundo plano:

```bash
node corpus/collector/src/download-subdl-catalog.js 2>&1 | tee corpus/collector/subdl-catalog-download.log
```

Acompanhe com `tail -f corpus/collector/subdl-catalog-download.log`.


### Complemento individual de episódios pendentes (SUBDL)

Execução: `node corpus/collector/src/download-missing-episodes.js` (adicione `--dry-run` para prévia).

O script consulta o catálogo SQLite e seleciona somente episódios sem arquivo associado. Faz busca SUBDL por série, temporada e episódio, importa o resultado individual e usa o importador existente com deduplicação SHA-256. Cada busca e download é reservado no ledger persistente `episode-download-ledger.json` antes da requisição; uma tentativa registrada não é repetida, inclusive quando falha. A pausa é de 10 segundos entre requisições HTTP. Os limites diários SUBDL existentes continuam aplicáveis.


### Complemento individual de episódios pendentes (Wyzie Subs)

A chave fica fora do repositório em `../wizie.txt`, na raiz de `hard_english` (o nome do arquivo é mantido como está). O script não imprime a chave nem a inclui nos logs.

Prévia:

```bash
node corpus/collector/src/download-missing-episodes-wyzie.js --dry-run
```

Execução completa:

```bash
node corpus/collector/src/download-missing-episodes-wyzie.js 2>&1 | tee corpus/collector/wyzie-episodes.log
```

Também aceita `--series=friends` e `--max-seasons=1` para limitar um teste. Consulta o catálogo e envia ao endpoint de temporada apenas os números dos episódios ainda sem legenda; baixa os resultados individuais e importa pelo `import-season-archive.php`, com deduplicação SHA-256. A chave gratuita tem limite de 1.000 créditos por dia UTC; o coletor impõe teto local conservador de 800 créditos, contando uma busca por episódio consultado e um crédito por download. Mantém pausa mínima de 10 segundos entre requisições HTTP. O ledger registra tentativas antes de cada chamada e não repete buscas nem downloads já tentados, inclusive após falhas. Respostas `pending` não são consultadas novamente automaticamente.
