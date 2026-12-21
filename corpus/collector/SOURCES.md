# Pesquisa e seleção de fontes de legendas

Atualizado em 20/12/2026.

## Catálogo de episódios

O inventário de episódios é obtido pelo TVmaze, usando a API pública:
- Pesquisa e identificação: `/singlesearch/shows?q=...`
- Episódios completos: `/shows/:id/episodes?specials=1`
- A opção `specials=1` inclui episódios especiais. A documentação informa que a lista padrão exclui especiais.
- Fonte/documentação: https://www.tvmaze.com/api

Os resultados são armazenados localmente e não são confundidos com a disponibilidade de legendas.

## Decisão para provedores de legendas

O coletor deve usar uma arquitetura API-first. Playwright será um adaptador de navegador apenas para provedores sem API documentada e cujo uso automatizado seja permitido.

Não usar scraping para substituir API oficial. Não contornar login, CAPTCHA, bloqueios, limites ou controles técnicos.

## Fontes candidatas

| Fonte | Acesso | Situação | Observações |
|---|---|---|---|
| OpenSubtitles.com | API REST oficial | Prioridade 1 | Busca por título/episódio e idioma. Exige API key e User-Agent. A API XML-RPC antiga foi descontinuada. |
| SUBDL | API oficial | Prioridade 2 | Busca por título, IMDb/TMDB, temporada, episódio e idioma. Exige API key. |
| Wyzie Subs | API agregadora | Prioridade 3 | Fontes dinâmicas; consultar a lista de fontes em runtime. Respeitar limites e termos. |
| Addic7ed | Site web | Reserva | Não foi identificada API pública oficial documentada. Não automatizar até validar termos e permissões. |

## Documentação

- OpenSubtitles API: https://opensubtitles.stoplight.io/docs/opensubtitles-api
- Aviso de encerramento da API XML-RPC: https://forum.opensubtitles.com/t/opensubtitles-org-api-final-shutdown-notice-for-non-vip-users/5045
- SUBDL API: https://subdl.com/api-doc/
- SUBDL Terms: https://subdl.com/terms
- Wyzie docs: https://docs.wyzie.io/subs/intro
- Wyzie sources: https://docs.wyzie.io/subs/sources
- Wyzie Terms: https://sub.wyzie.io/legal/terms

## Estratégia de coleta de legendas

1. Usar a lista local de episódios como fila de pesquisa.
2. Consultar provedores para idioma inglês (`en`).
3. Associar cada resultado a um episódio por identificador estável, temporada e número; resultados ambíguos ficam sem associação automática.
4. Guardar cada descoberta independente: provedor, ID do resultado, idioma, release, nome/formato do arquivo, URL e data.
5. O gráfico conta episódios distintos com pelo menos uma descoberta, não arquivos.
6. Nenhum arquivo será baixado durante a fase de catalogação.

## Papel do Playwright

Playwright é ferramenta de automação de navegador, não provedor. APIs REST não precisam de navegador. Só usar navegador onde os termos permitirem automação normal.
