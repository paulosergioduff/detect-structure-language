# Hard English — processador preliminar do corpus (v1)

## Pipeline atual — gravação direta no MySQL

O processador lê os roteiros, divide cada unidade de diálogo em janelas de 3, 4 e 5 palavras, detecta as famílias fonéticas heurísticas e grava diretamente no MySQL.

O banco THP disponível concede ao usuário da aplicação acesso somente a thp_wordpress. Para não tocar nas tabelas do WordPress, o Hard English usa tabelas próprias:

- he_snapshot: sequências por série, ocorrências e indicadores fonéticos.
- he_corpus_sources: métricas de cada roteiro.
- he_snapshot_global: visão agregada das séries.

A configuração fica em .env, ignorado pelo Git: DB_HOST, DB_USER, DB_PASSWORD e DB_NAME. O processador roda na imagem PHP 5.4.45 e usa a rede Docker compartilhada entre thp-web e thp-db.

### Fontes selecionadas

- Friends: v0/series/friends/*.html, somente arquivos canônicos no padrão NNNN.html ou NNNN-NNNN.html: 227 roteiros.
- How I Met Your Mother: v0/series/how/*-annotated.txt: 104 roteiros.
- A pasta de legendas da primeira temporada de Friends e os ZIPs não são lidos.

### Execução

Na raiz do clone:

    bash v1/run-series.sh --reset

O argumento --reset limpa somente os dados destas duas séries e inicia do zero. Sem --reset, o processador retoma pelos arquivos já confirmados. --limit=N restringe a execução a um lote, útil para acompanhar o progresso:

    bash v1/run-series.sh --reset --limit=25
    bash v1/run-series.sh --limit=25

Cada arquivo é confirmado em uma transação própria. Se houver interrupção, os arquivos já confirmados permanecem no banco; a execução seguinte os ignora e continua. O marcador v1/data/processing.ok só aparece quando todos os 331 roteiros terminam.

O script abre o container PHP e mostra o progresso por arquivo. Ao final, deixa um shell aberto para inspeção; digite exit para retornar.

### Arquivos principais

- process-series-container.php: parser, detecção heurística e gravação MySQL; compatível com PHP 5.4.45.
- run-series.sh: valida os containers, detecta a rede compartilhada, impede execuções simultâneas e inicia o processador.
- preview.php: consulta o MySQL e mostra frequências, indicadores e fontes.
- schema.mysql.sql: documentação do esquema.

Limite da POC: o processamento conta janelas de palavras, não estruturas linguísticas abstratas. Os indicadores fonéticos são candidatos heurísticos baseados em grafia e exceções lexicais.

---

## Histórico: pipeline POC anterior (process-corpus.php)

## Pipeline POC anterior (process-corpus.php)

Processar o corpus disponível, gerar janelas de 3, 4 e 5 palavras e registrar candidatos de linking descritos na legenda linking-words.en.vtt.

Esta versão não implementa o algoritmo pedagógico de priorização. Ela produz dados consultáveis para que frequência, distribuição e complexidade sejam investigadas posteriormente.

### Fontes usadas pela POC anterior

O processador lê diretamente os arquivos ZIP, sem extrair cópias permanentes:

- v0/series/How-i-met-your-mother-dialouge-parser-master.zip: arquivos data/*-annotated.txt.
- v0/series/Friends - season 1.en.zip: uma legenda .en.srt por episódio; variantes SAiNTS e 720p são ignoradas para não contar o mesmo episódio várias vezes.
- Legendas .srt soltas em v0/series/ somente quando o episódio não estiver representado no ZIP.

friends-master.zip não é incluído nesta primeira rodada: é um conjunto HTML/ebook, não a coleção de legendas selecionada para este experimento.
Arquivos teste*.txt também ficam fora do corpus.

### Execução da POC anterior

Na raiz do clone:

    php v1/process-corpus.php
    php -S 127.0.0.1:8083 -t v1

Abrir no navegador: http://localhost:8083/preview.php

Banco de dados gerado: v1/data/corpus.sqlite (arquivo local, ignorado pelo Git).

O processador limpa e reconstrói as tabelas a cada execução. Assim, executar novamente não duplica contagens.

### Modelo de dados da POC anterior

### snapshot

| Campo | Tipo | Significado |
|---|---|---|
| structure | texto, único | Sequência normalizada em minúsculas |
| occurrences | inteiro | Quantas vezes a sequência apareceu no corpus |
| family | inteiro (3–5) | Quantidade de palavras da sequência |
| phonetic_cc_identical | booleano | Consoantes finais/iniciais com grafema igual e som candidato igual |
| phonetic_cc_same_sound | booleano | Mesmo som consonantal com grafias diferentes |
| phonetic_cc_similar | booleano | Par consonantal semelhante (ex.: sonoro/surdo) |
| phonetic_affricate_exception | booleano | Exceção de /tʃ/ ou /dʒ/ em fronteira de palavras |
| phonetic_consonant_vowel | booleano | Consoante final seguida de vogal inicial |
| phonetic_vowel_vowel | booleano | Vogal final seguida de vogal inicial |
| phonetics | inteiro | Soma dos seis indicadores booleanos distintos |

Os indicadores são agregados por sequência: se qualquer ocorrência daquela sequência apresentar uma família, o respectivo campo fica 1. phonetics é recalculado como a soma desses seis campos; não soma repetidamente a mesma família em cada ocorrência. Ainda não significa grau de complexidade. A definição de quais famílias são complexas será uma análise posterior.

### corpus_sources

Registra cada arquivo processado, formato, unidades de diálogo, tokens e janelas geradas. Isso permite conferir a cobertura do corpus utilizado.

### Consultas de investigação da POC anterior

    -- Estruturas mais frequentes
    SELECT structure, family, occurrences, phonetics
    FROM snapshot
    ORDER BY occurrences DESC
    LIMIT 50;

    -- Estruturas com pelo menos duas famílias fonéticas detectadas
    SELECT structure, family, occurrences, phonetics
    FROM snapshot
    WHERE phonetics >= 2
    ORDER BY occurrences DESC;

    -- Frequência de cada indicador
    SELECT
      SUM(phonetic_cc_identical) AS cc_identical,
      SUM(phonetic_cc_same_sound) AS cc_same_sound,
      SUM(phonetic_cc_similar) AS cc_similar,
      SUM(phonetic_affricate_exception) AS affricate_exception,
      SUM(phonetic_consonant_vowel) AS consonant_vowel,
      SUM(phonetic_vowel_vowel) AS vowel_vowel
    FROM snapshot;

    -- Frequência por tamanho de janela
    SELECT family, COUNT(*) AS unique_structures, SUM(occurrences) AS total_occurrences
    FROM snapshot
    GROUP BY family
    ORDER BY family;

### Limites conhecidos da POC anterior

A legenda descreve sons, mas o corpus contém texto escrito. Sem transcrição fonética ou alinhamento de áudio, esta versão usa regras ortográficas e exceções lexicais para gerar candidatos, não uma análise fonética definitiva.

As categorias implementadas seguem os exemplos da legenda: consoantes idênticas, mesmo som com grafias diferentes, consoantes semelhantes, exceções de africadas, consoante-vogal e vogal-vogal. As regras podem produzir falsos positivos e falsos negativos, especialmente por causa de homógrafos, pronúncia variável, sotaques e palavras com grafia irregular.

As janelas são geradas dentro de cada unidade de legenda/linha de diálogo; não cruzam automaticamente o limite entre legendas ou falas. A segmentação também é uma hipótese de processamento que poderá ser refinada.

### Compatibilidade do banco da POC anterior

- A execução preliminar usa SQLite local (v1/data/corpus.sqlite) para não depender das credenciais do MySQL local nem alterar bancos de outros projetos.
- schema.mysql.sql documenta o esquema equivalente para MySQL 5.5+, preservando compatibilidade com o MySQL antigo disponível no ambiente.
- O campo antigo ocorrencies foi corrigido para occurrences nesta versão nova. O projeto v0 permanece preservado.


## Resultado histórico da primeira POC (SQLite, não é o processamento atual)

Processamento executado em 20/12/2026:

| Métrica | Resultado |
|---|---:|
| Arquivos processados | 128 |
| HIMYM (transcrições anotadas) | 104 |
| Friends (legendas SRT) | 24 |
| Unidades de diálogo/legenda | 39.661 |
| Tokens | 363.381 |
| Janelas de 3 a 5 palavras | 762.316 |
| Estruturas únicas | 661.861 |
| Estruturas com pelo menos um indicador | 422.437 |

Soma das estruturas únicas com cada indicador ativo (as categorias podem se sobrepor):

| Indicador | Estruturas |
|---|---:|
| Consoantes idênticas | 38.904 |
| Mesmo som, grafias diferentes | 4.226 |
| Consoantes semelhantes | 22.979 |
| Exceção de africadas | 153 |
| Consoante + vogal | 322.172 |
| Vogal + vogal | 97.918 |

Os indicadores são contagens de estruturas únicas em que a família apareceu pelo menos uma vez, não contagens de todas as fronteiras fonéticas do corpus. Uma sequência pode estar em mais de uma categoria.

Os exemplos da legenda foram cobertos por 16 testes automatizados, incluindo "that time", "look cool", "cheese sandwich", "breathe through", "each choice", "orange juice", "when Anna", "two apples" e "he asked". Resultado: 16 aprovados, 0 falhas.

Os números são um primeiro retrato do corpus e da heurística atual; não devem ser interpretados como estatística definitiva da pronúncia do inglês.
