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

- `php tests/run.php`: 152 verificacoes sem banco e sem rede (calendario, alertas de seguranca, todas as regras de alerta, validacao do ingest, mensagem, canal WhatsApp com HTTP falso, tokens).
- **Nao coberto por teste automatico:** a gravacao no Postgres (`Ingest::ingestBackup`, `Tick::apply`, `Notifier::dispatchPending`). Validar sobre o dump restaurado antes de ligar os agentes: ingest de um evento de teste, evento repetido, evento atrasado, um ciclo do `tick.php` com um job forcado a atrasar, e `health.php`.

## Pendente de decisao do operador

Numero(s) de destino (D-N6), instancia remetente (D-N7), canal secundario (D-N9), regras de mensagem e horario do resumo (D-N10), catalogo (D-N11: incluir PBS local, PBS para S3 e o dump do ERP).

## Alertas de seguranca por WhatsApp (S1/S2/S3)

**Data:** 2026-12-19 · **Estado:** codigo, testes, migracao e backtest prontos; **desligado por padrao** (`NOC_SEC_ENABLED`), nada em producao.

### Por que

Os eventos Windows 4625 (falha de logon) e 4740 (conta bloqueada) ja eram gravados em `security_events`, mas nao geravam aviso. Medicao de 19/12/2026 (projeto VPS): ~99% das falhas do cliente DNT vem de IP interno e 94,6% de uma unica conta (ruido); as falhas de IP publico sao poucas (0 a 26/dia) e **distribuidas** (muitos IPs, ate 2 tentativas por IP na hora). Logo a regra util e **agregada por servidor**, nao "N falhas do mesmo IP".

### Regras (valores padrao; configuraveis por ambiente)

| Regra | Condicao | Gravidade | Cooldown |
|---|---|---|---|
| S1 | qualquer 4740 novo | high | 6 h por (empresa, servidor, conta) |
| S2 | >= 10 falhas 4625 de **IP publico** em 60 min (janela deslizante por `event_timestamp`) por (empresa, servidor); >= 30 = high | medium / high | 6 h por (empresa, servidor) e gravidade |
| S3 | >= 5 contas distintas falhando do mesmo IP publico em 15 min. **Desligada por padrao** | medium | 6 h |

- Falhas internas (RFC1918, loopback, link-local, ULA, CGNAT 100.64/10, IPv4 mapeado nessas faixas) e **sem IP** (vazio, `-`, invalido) **nunca contam**. Fora do escopo: volume interno e 4624 (o agente nao envia).
- **Evento atrasado nao alerta "agora":** so contam eventos com `received_at - event_timestamp <= NOC_SEC_MAX_LATE_MIN` (120). Reenvio em massa/`-BootstrapLastEvents` fica de fora.
- `dedup_key` = `SEC|regra|empresa|servidor|sujeito|AAAAMMDD|bloco` (UTC; bloco = hora / cooldown, calculado pelo evento mais recente da janela, para a chave nao mudar enquanto nao chegam eventos novos). Em S2 o sujeito e a gravidade: medium e depois high no mesmo bloco geram dois avisos (escalonamento). Limite conhecido: o cooldown e por bloco fixo de relogio; um problema que cruza a virada do bloco pode avisar de novo.
- Mensagem: so `title/message/severity` (nunca `raw_payload_json`, token ou telefone); texto vindo de agente (conta, servidor) e limpo de caracteres de controle e quebras de linha; janela em America/Sao_Paulo; ate 3 IPs; maximo 1500 caracteres, corte seguro em UTF-8. O IP e a conta aparecem so na mensagem enviada ao operador.

### Pecas

- `src/Noc/SecurityAlertEngine.php`: **funcao pura** (limiares, cooldown, classificacao de IP, resumo, simulacao). `decide()`, `classifyIp()`, `backtest()`, `summaryLines()`, `configFromEnv()`.
- `src/Noc/SecurityMonitor.php`: leitura de `security_events` (colunas conferidas no INSERT de `Ingest::ingestSecurity`) e gravacao em `security_alert_events` (`ON CONFLICT (dedup_key) DO NOTHING`).
- `src/Noc/Notifier.php`: `formatSecurityText()` e `dispatchPendingSecurity()` (mesma reserva atomica `UPDATE ... RETURNING`, 5 tentativas, 2 min). `dispatchPending` (backup) **nao foi alterado**.
- `src/Noc/Tick.php`: passo de seguranca **isolado** (`try/catch` proprio na avaliacao e no envio): falha ali nao impede a avaliacao dos backups, o envio dos pendentes de backup nem o batimento; o erro vai para o log e para o relatorio do ciclo (`security.error`), sem mudar o codigo de saida.
- `sql/noc_v2_security_alerts.sql`: tabela `security_alert_events` + 2 indices (idempotente). Nao altera `backup_alert_events` nem `security_events`. Marca d'agua informativa: `noc_runtime.security_last_eval_at`.
- `bin/security-backtest.php`: simulacao somente leitura sobre o historico.
- Resumo diario (08:00): uma linha por servidor com falhas internas / publicas / sem IP / bloqueios nas ultimas 24 h e **quando chegou o ultimo evento** (agente mudo fica visivel). Controlado por `NOC_SEC_SUMMARY` (padrao ligado), independente de `NOC_SEC_ENABLED`.

### Variaveis (valores reais so no Coolify)

| Variavel | Padrao | Uso |
|---|---|---|
| `NOC_SEC_ENABLED` | 0 | liga a avaliacao e o envio dos alertas |
| `NOC_SEC_S2_MEDIUM` / `NOC_SEC_S2_HIGH` | 10 / 30 | limiares de S2 |
| `NOC_SEC_S2_WINDOW_MIN` | 60 | janela de S2 |
| `NOC_SEC_S2_COOLDOWN_HOURS` / `NOC_SEC_S1_COOLDOWN_HOURS` | 6 / 6 | cooldown (1 a 24) |
| `NOC_SEC_S3_ENABLED` | 0 | liga S3 |
| `NOC_SEC_S3_ACCOUNTS` / `NOC_SEC_S3_WINDOW_MIN` / `NOC_SEC_S3_COOLDOWN_HOURS` | 5 / 15 / 6 | ajustes de S3 |
| `NOC_SEC_MAX_LATE_MIN` | 120 | descarta evento recebido com mais atraso que isso |
| `NOC_SEC_SUMMARY` | 1 | linha de seguranca no resumo diario |

### Decisoes do operador (19/12/2026)

D-S1 limiares padrao do prompt (10 medium / 30 high, cooldown 6 h), a confirmar pelo backtest; D-S2 S3 desligada; D-S3 linha de seguranca no resumo diario: sim; D-S4 agentes continuam em 5 min (DNT) e 15 min (Piloto). Se o intervalo do agente subir para 1 h, subir tambem `NOC_SEC_MAX_LATE_MIN` (~180) e lembrar que o alerta chega com ate 1 h de atraso.

### Como ativar (operador)

1. Backup do banco; aplicar a migracao: `psql -v ON_ERROR_STOP=1 -d <banco> -f sql/noc_v2_security_alerts.sql` (pode repetir).
2. Rodar o backtest no banco real e conferir a ordem de grandeza: `php bin/security-backtest.php --days=30`. Esperado: ~4 alertas S2 em 30 dias no cliente DNT e 0 a 1 no Piloto; mais de ~1/semana pede subir `NOC_SEC_S2_MEDIUM`.
3. Publicar o codigo (push/deploy a cargo do operador). Com `NOC_SEC_ENABLED` ausente nada muda, exceto a linha de seguranca no resumo diario (desligue com `NOC_SEC_SUMMARY=0` se nao quiser).
4. No Coolify: `NOC_SEC_ENABLED=1` (e ajustes `NOC_SEC_*` se o backtest pedir). Na primeira avaliacao, rajadas das ultimas 2 h podem gerar um aviso.
5. Conferir: `php bin/tick.php` mostra `security` e `dispatch_security`; `SELECT rule, severity, notified_at, last_send_error FROM security_alert_events ORDER BY id DESC LIMIT 10;`.

**Reversao:** `NOC_SEC_ENABLED=0` (ou remover a variavel) desliga tudo na hora; `NOC_SEC_SUMMARY=0` remove a linha do resumo. Para desfazer a migracao: `DROP TABLE IF EXISTS security_alert_events;` (nada depende dela). Reverter o codigo e voltar ao commit publicado anterior.

### Ensaio no dump restaurado (nao executado: exige banco)

1. Restaurar o dump na VPS nova e aplicar as duas migracoes.
2. `php bin/security-backtest.php --days=30 --step=5` e comparar com a tabela acima.
3. Com `NOC_SEC_ENABLED=1` e **sem** canais configurados (sem `NOC_EVOLUTION_*`): `php bin/tick.php`; conferir `security_alert_events` criado, `notified_at` nulo e nenhuma mensagem enviada. Rodar de novo: nenhuma linha nova (dedup).
4. Inserir em `security_events` um 4740 de teste recente (conta ficticia) e um lote de 10+ 4625 com IPs de documentacao (`203.0.113.x`) nos ultimos 30 min; rodar o ciclo; conferir S1 e S2; configurar um numero de teste e conferir o envio, o texto e que um segundo `tick.php` (ou dois simultaneos) nao reenviam.
5. Inserir eventos com `event_timestamp` de dias atras e `received_at` agora: nao pode haver alerta.
6. Provocar erro (renomear a tabela `security_alert_events` na copia): o ciclo deve concluir, gravar `last_tick_at` e avaliar os backups normalmente.

### Riscos abertos

- **Agente que para de enviar** (evento atrasado 6 dias no Piloto, causa nao verificada): fora desta entrega. O resumo diario passa a mostrar "ultimo evento ha N h", mas falta um batimento por agente com alerta proprio.
- O DDL de `security_events` **nao esta no repositorio** (o prompt citava `sql/security_events_phase1.sql`, que nao existe aqui nem no historico): tipos e a UNIQUE de `event_uid` so foram inferidos do `INSERT ... ON CONFLICT (event_uid)` e do `SecurityBoardService`.
- Valores `'4625'`/`'4740'` em `event_type`: vindos das medicoes do prompt; o `ingest` aceita texto livre. Confirmar no backtest (se ele listar zero eventos, o filtro nao bate).
- Nenhum teste automatico cobre a gravacao no Postgres (so o ensaio acima).
