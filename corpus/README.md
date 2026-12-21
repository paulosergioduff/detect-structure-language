# Hard English — catálogo do corpus

## Estratégia de coleta

A estratégia operacional consolidada, os resultados medidos e as regras de proteção dos provedores estão em [ESTRATEGIA-COLETA.html](ESTRATEGIA-COLETA.html).

O catálogo de séries, episódios e descobertas de legendas fica em SQLite, separado do banco analítico Rust.

## Identificadores e deduplicação

- Cada série possui um `series_code` único, por exemplo `FRIENDS`.
- Cada episódio possui um `episode_code` único, por exemplo `FRIENDS-S01E01`.
- O banco impõe `UNIQUE(series_code)`, `UNIQUE(episode_code)` e `UNIQUE(series_id, season, episode_number)`.
- Descobertas de um mesmo provedor são deduplicadas por `UNIQUE(provider, provider_result_id)`.
- Arquivos efetivamente baixados entram em `subtitle_assets`, com `sha256 UNIQUE`. O mesmo conteúdo binário vindo de dois provedores é armazenado uma única vez; `episode_subtitle_assets` liga o arquivo ao episódio e `subtitle_discoveries` preserva a origem de cada descoberta.

Antes do download, nome/release podem indicar uma duplicata provável, mas não provam identidade. O SHA-256 do conteúdo é a garantia para arquivos byte a byte idênticos. Legendas com codificação ou formatação diferente podem ter hashes diferentes mesmo com o mesmo texto.

## Sincronizar todos os episódios

Na raiz do repositório:

```bash
php corpus/sync-episodes.php
```

O sincronizador consulta o catálogo público do TVmaze, valida os títulos, usa IDs fixos para títulos ambíguos (Frasier original e The Office US) e importa a lista de episódios com `specials=1`. A operação é idempotente.

Fonte: https://www.tvmaze.com/api

## Interface

```bash
php -S 127.0.0.1:8090 -t corpus
```

Abra http://127.0.0.1:8090/. O gráfico representa a fração de episódios que possuem pelo menos uma descoberta de legenda em inglês. O numerador conta episódios distintos, não quantidade de arquivos.

## Download de teste concluído

Uma única temporada foi baixada com Playwright:
- Série: Friends (`FRIENDS`)
- Temporada: 1
- Provedor: TVSubtitles.net
- Página: https://www.tvsubtitles.net/subtitle-65-1-en.html
- Pacote: `corpus/downloads/friends/season-01/Friends - season 1.en.zip`
- Resultado: 24 arquivos SRT associados a 24 episódios; 24 hashes SHA-256 únicos; zero arquivos sem associação.
- O importador usado foi `corpus/import-season-archive.php`.

Os arquivos baixados ficam em `corpus/downloads/`, ignorados pelo Git. Nenhuma outra série ou temporada foi baixada.

## Descobertas sem download

O endpoint `POST /api/register-discovery.php` exige `X-Corpus-Token` e `CORPUS_INGEST_TOKEN`. Pode receber `episode_code` (preferencial) ou `series_slug` + `season` + `episode_number`. A API só associa o resultado a um episódio existente e impede que o mesmo ID do provedor seja associado a episódios diferentes.

OpenSubtitles, SUBDL e Wyzie continuam disponíveis como próximos adaptadores, mas exigem credenciais próprias para consultas completas. Ausência de resultado não prova ausência de legenda.

## Banco analítico

O banco Rust continua em `../v2-rust/data/series.sqlite`. O script `reset-processing-database.sh` remove somente esse banco e seus arquivos auxiliares, após confirmação digitada.
