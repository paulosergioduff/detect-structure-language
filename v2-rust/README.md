# Hard English — Rust + SQLite

Processador Rust/SQLite do corpus, com a análise de sequências isolada em uma biblioteca Rust (**src/lib.rs**).

## Arquitetura

- **src/lib.rs**: biblioteca de análise. Recebe uma sequência de palavras já tokenizadas por meio de **analyze_words(&[String])** e devolve um **StructureAnalysis** com os indicadores encontrados nas fronteiras entre palavras.
- **src/main.rs**: aplicação executável. Descobre e lê as fontes, extrai unidades de diálogo, tokeniza, cria janelas de 3–5 palavras, chama a biblioteca e persiste os agregados no SQLite.
- **data/series.sqlite**: banco gerado pelo processador.

A biblioteca não depende do parser, do corpus, do SQLite ou da interface web. Seu contrato é uma coleção de palavras; a implementação atual avalia a última letra de uma palavra e a primeira da seguinte, por meio de heurísticas ortográficas. A correspondência entre grafia e som está encapsulada na biblioteca para poder evoluir separadamente — por exemplo, para tratar **w** com valor próximo de /u/ ou o comportamento variável de **th**.

Os indicadores atuais são candidatos heurísticos, não transcrição fonética nem confirmação da realização no áudio. O escopo atual é deliberadamente simples e limitado à fronteira entre palavras.

## Testes

Executar a partir da raiz do repositório:

~~~bash
BINDGEN_EXTRA_CLANG_ARGS="-I$(gcc -print-file-name=include)" cargo test --manifest-path v2-rust/Cargo.toml
~~~

Os testes da biblioteca ficam junto dela, em **src/lib.rs**; os testes de extração/tokenização do processador ficam em **src/main.rs**.

## Pipeline

- Rust lê os 227 HTML canônicos de Friends (**v0/series/friends/**).
- Rust lê os 104 TXT anotados de How I Met Your Mother (**v0/series/how/**).
- A extração HTML usa libxml2.
- As janelas de 3, 4 e 5 palavras são analisadas pela biblioteca.
- Cada roteiro é agregado em memória e gravado em uma transação SQLite.
- Índices secundários e a tabela global são construídos ao final.
- O preview PHP consulta o banco SQLite.

## Dependências

- Rust/Cargo e GCC.
- **libxml2-dev** e libclang (usados pelo crate libxml/bindgen).
- PHP com PDO SQLite para o preview.

O script **run.sh** configura o caminho dos headers do GCC para o bindgen durante a compilação.

## Executar

Na raiz do repositório:

~~~bash
bash v2-rust/run.sh
~~~

Reconstruir o banco do zero:

~~~bash
bash v2-rust/run.sh --reset
~~~

Processar em lotes:

~~~bash
bash v2-rust/run.sh --reset --limit=25
bash v2-rust/run.sh --limit=25
~~~

Sem **--reset**, fontes já registradas são ignoradas e a execução continua. Cada roteiro é confirmado em transação própria. O comando **--audit** percorre as fontes e imprime métricas por roteiro sem gravar no banco.

## Preview

~~~bash
bash v2-rust/start-preview.sh
~~~

Abrir http://127.0.0.1:8084/preview.php.

Encerrar:

~~~bash
bash v2-rust/stop-preview.sh
~~~

## Limites atuais

- Uma janela de palavras é uma sequência observada, não uma estrutura linguística abstrata.
- A biblioteca atualmente analisa apenas a última letra da palavra anterior e a primeira letra da palavra seguinte.
- As regras de correspondência grafia/som são heurísticas provisórias. Não modelam todos os valores fonéticos de **w**, **th**, vogais, homógrafos ou variação de pronúncia.
- Os indicadores são agregados por sequência no banco; não preservam ainda cada evento/fronteira individual.
- A análise fonêmica mais completa será uma evolução interna da biblioteca, sem exigir que o processador conheça essas regras.
