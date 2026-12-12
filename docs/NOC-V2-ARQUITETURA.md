# NOC v2: ingest autenticado, alerta por WhatsApp e vigia externo

**Data:** 2026-12-12 · **Branch:** `noc-v2-ingest-alertas` · **Decisao de origem:** ADR 0005 do projeto VPS (`C:\Projetos\VPS\docs\ia\decisoes\0005-redesenhar-noc-com-alerta-whatsapp.md`)

## Por que existe

O NOC antigo so **mostrava** o estado. Ingestao e regras de alerta moravam em tres workflows do n8n (fora deste repositorio), o webhook nao tinha autenticacao e montava SQL por texto, o job que nao rodava nunca virava alerta, e o unico "aviso" gravado em banco nunca virava mensagem. Evidencia: Piloto/MATRIZ em WARNING cronico por ~74 dias sem ninguem saber, e o PBS desligado por 17 dias sem aviso.

## O que mudou

| Antes (n8n) | Agora (este codigo) |
|---|---|
| Webhook `n8n.../webhook/backup-monitor` sem autenticacao | `POST api/ingest-backup.php` com token por agente (`X-NOC-Token`) |
| SQL com texto interpolado | consultas preparadas (PDO), uma transacao por evento |
| Evento repetido mexia nos contadores | `event_uid` repetido e ignorado (nao mexe no estado) |
| Evento atrasado podia rebaixar o estado | so atualiza o estado se `timestamp_fim` >= ultimo visto |
| Sem "nao rodou" | **MISSED**: avaliador compara o ultimo contato com o calendario do job |
| Alerta so gravado | **WhatsApp** (Evolution) + canal secundario opcional, com reenvio e sem duplicar |
| Fechava incidente em silencio | aviso de **RECOVERY**; **REMINDER** a cada 12 h enquanto durar |
| Chave de alerta repetida nunca mais alertava | chave inclui o evento/dia, entao o mesmo erro volta a alertar |
| Ninguem vigiava o NOC | `api/health.php` + vigia externo (`scripts/watchdog_hostgator.php`) |
| Sem resumo | resumo diario por WhatsApp (08:00, fuso `America/Sao_Paulo`) |

## Pecas

- `src/Noc/Schedule.php`: ultimo horario esperado (daily; weekly com dias ISO em `schedule_expr`, ex. `7`).
- `src/Noc/AlertEngine.php`: **funcao pura** de decisao (OPEN/RESOLVE/REMIND/NOOP). Testada em `tests/run.php`.
- `src/Noc/Ingest.php`: validacao e gravacao de backup e de seguranca.
- `src/Noc/Notifier.php`: envio com reserva no banco (`send_attempts`, `last_attempt_at`), canais em ordem, reenvio.
- `src/Noc/Tick.php`: um ciclo (avaliar, gravar, enviar, resumo diario, batimento).
- `src/Noc/Tokens.php`: tokens por agente (so o hash SHA-256 fica no banco).
- `api/ingest-backup.php`, `api/ingest-security.php`, `api/health.php`.
- `bin/tick.php` (ciclo, a cada 5 min), `bin/migrate.php`, `bin/create-token.php`, `bin/send-test.php`. Todos recusam rodar via web.
- `sql/noc_v2_phase1.sql`: migracao idempotente.
- `scripts/watchdog_hostgator.php`: vigia externo (cron na HostGator, so PHP + curl + mail()).

## Regras de alerta (por job ativo do catalogo)

1. **ERROR** no ultimo evento: abre incidente e avisa (gravidade = `criticality`; `repository_locked` = critical).
2. **MISSED**: passou `expected_start_time + grace_minutes` do ultimo horario esperado e o ultimo contato e anterior a `esperado - early_tolerance_minutes` (padrao 360). A tolerancia existe porque alguns jobs rodam mais cedo que o cadastrado (ex.: DNT PVE2 roda 00:20 e esta cadastrado 02:00); sem ela haveria falso alerta todo dia.
3. **WARNING** repetido: politica `track` e 2 ou mais execucoes seguidas com aviso.
4. **RECOVERY**: incidente aberto e o job voltou a OK e em dia.
5. **REMINDER**: incidente aberto ha mais de 12 h desde o ultimo aviso do job.
6. Tipo de calendario desconhecido (`schedule_type` fora de daily/weekly): **nao** alerta por atraso.

Limite conhecido: se o incidente esta aberto por MISSED e depois o job roda com ERROR, nao ha novo aviso (so o lembrete, que traz o estado atual). Se isso incomodar, vira um aviso de escalonamento na proxima fase.

## Variaveis de ambiente (segredos so aqui; nunca em arquivo versionado)

| Variavel | Uso |
|---|---|
| `DB_DSN`, `DB_USER`, `DB_PASS` | conexao Postgres (ja existiam) |
| `NOC_EVOLUTION_URL` | base do Evolution, ex. `https://zap.ntainformatica.com.br` |
| `NOC_EVOLUTION_INSTANCE` | instancia que envia (decisao D-N7) |
| `NOC_EVOLUTION_APIKEY` | chave da API do Evolution |
| `NOC_WA_TO` | numeros de destino, so digitos com DDI, separados por virgula (decisao D-N6) |
| `NOC_FALLBACK_WEBHOOK_URL` | canal secundario opcional (JSON `{text,title,severity,type}`) |
| `NOC_BASE_URL` | link do painel que vai na mensagem |
| `NOC_REMINDER_HOURS` (12), `NOC_SUMMARY_HOUR` (8; -1 desliga), `NOC_MAX_ATTEMPTS` (5), `NOC_HEALTH_MAX_TICK_AGE_MIN` (15) | ajustes |

## Implantacao (Coolify, VPS nova)

1. App novo no Coolify a partir de `github.com/ntainformatica/sistemabackup`, branch `noc-v2-ingest-alertas` (depois `main`), com o `Dockerfile`; Postgres 18 do Coolify com o dump restaurado; variaveis acima.
2. `php bin/migrate.php` (uma vez; pode repetir).
3. `php bin/create-token.php "<agente>" backup|security|health` para cada agente e para o vigia (`health`). O token aparece uma vez.
4. `php bin/send-test.php` valida numero, instancia e chave antes de ligar o ciclo.
5. Tarefa agendada do Coolify: `php /var/www/html/bin/tick.php` a cada 5 minutos.
6. Vigia externo: copiar `scripts/watchdog_hostgator.php` para a HostGator com um `watchdog.config.php` proprio e criar o cron de 5 minutos.
7. Agentes: trocar a URL para `https://<dominio>/api/ingest-backup.php` e enviar o cabecalho `X-NOC-Token`. O JSON e o mesmo. Durante a transicao, enviar para os dois (n8n e NOC v2) e comparar.

## Testes

- `php tests/run.php`: 66 verificacoes sem banco e sem rede (calendario, todas as regras de alerta, validacao do ingest, mensagem, canal WhatsApp com HTTP falso, tokens).
- **Nao coberto por teste automatico:** a gravacao no Postgres (`Ingest::ingestBackup`, `Tick::apply`, `Notifier::dispatchPending`). Validar sobre o dump restaurado antes de ligar os agentes: ingest de um evento de teste, evento repetido, evento atrasado, um ciclo do `tick.php` com um job forcado a atrasar, e `health.php`.

## Pendente de decisao do operador

Numero(s) de destino (D-N6), instancia remetente (D-N7), canal secundario (D-N9), regras de mensagem e horario do resumo (D-N10), catalogo (D-N11: incluir PBS local, PBS para S3 e o dump do ERP).
