<?php

declare(strict_types=1);

require_once __DIR__ . '/Env.php';

/**
 * NOC v2 - alertas de seguranca (Windows 4625 = falha de logon, 4740 = conta bloqueada).
 *
 * Funcao PURA, como o NocAlertEngine: sem banco e sem rede. Recebe eventos ja lidos e devolve decisoes.
 *
 *  S1  conta bloqueada (4740): qualquer evento novo -> high; cooldown por (empresa, servidor, conta).
 *  S2  rajada de falhas de IP PUBLICO por (empresa, servidor) na janela deslizante: >= medium -> medium,
 *      >= high -> high. Falhas internas e sem IP nunca contam.
 *  S3  (desligada por padrao) varias contas distintas falhando do mesmo IP publico (spray de senhas).
 *
 * Eventos atrasados (recebidos muito depois de acontecerem: reenvio em massa, -BootstrapLastEvents) nao
 * disparam alerta "agora": contam so os eventos cuja diferenca received_at - event_timestamp <= max_late_min.
 */
final class NocSecurityAlertEngine
{
    public const DEFAULTS = [
        'enabled' => false,          // NOC_SEC_ENABLED: so liga depois do backtest
        's1_cooldown_hours' => 6,    // NOC_SEC_S1_COOLDOWN_HOURS
        's2_window_min' => 60,       // NOC_SEC_S2_WINDOW_MIN
        's2_medium' => 10,           // NOC_SEC_S2_MEDIUM
        's2_high' => 30,             // NOC_SEC_S2_HIGH
        's2_cooldown_hours' => 6,    // NOC_SEC_S2_COOLDOWN_HOURS
        's3_enabled' => false,       // NOC_SEC_S3_ENABLED
        's3_accounts' => 5,          // NOC_SEC_S3_ACCOUNTS
        's3_window_min' => 15,       // NOC_SEC_S3_WINDOW_MIN
        's3_cooldown_hours' => 6,    // NOC_SEC_S3_COOLDOWN_HOURS
        'max_late_min' => 120,       // NOC_SEC_MAX_LATE_MIN
        'summary' => true,           // NOC_SEC_SUMMARY: linha de seguranca no resumo diario
    ];

    private const TZ_DISPLAY = 'America/Sao_Paulo';

    /** @return array<string,mixed> */
    public static function configFromEnv(): array
    {
        $i = static fn (string $k, int $d, int $min, int $max): int =>
            max($min, min($max, (int) (noc_env($k, (string) $d) ?? (string) $d)));
        $b = static fn (string $k, bool $d): bool =>
            in_array(strtolower((string) (noc_env($k, $d ? '1' : '0') ?? '')), ['1', 'true', 'yes', 'on', 'sim'], true);
        $d = self::DEFAULTS;
        return [
            'enabled' => $b('NOC_SEC_ENABLED', $d['enabled']),
            's1_cooldown_hours' => $i('NOC_SEC_S1_COOLDOWN_HOURS', $d['s1_cooldown_hours'], 1, 24),
            's2_window_min' => $i('NOC_SEC_S2_WINDOW_MIN', $d['s2_window_min'], 5, 720),
            's2_medium' => $i('NOC_SEC_S2_MEDIUM', $d['s2_medium'], 1, 100000),
            's2_high' => $i('NOC_SEC_S2_HIGH', $d['s2_high'], 1, 100000),
            's2_cooldown_hours' => $i('NOC_SEC_S2_COOLDOWN_HOURS', $d['s2_cooldown_hours'], 1, 24),
            's3_enabled' => $b('NOC_SEC_S3_ENABLED', $d['s3_enabled']),
            's3_accounts' => $i('NOC_SEC_S3_ACCOUNTS', $d['s3_accounts'], 2, 1000),
            's3_window_min' => $i('NOC_SEC_S3_WINDOW_MIN', $d['s3_window_min'], 5, 720),
            's3_cooldown_hours' => $i('NOC_SEC_S3_COOLDOWN_HOURS', $d['s3_cooldown_hours'], 1, 24),
            'max_late_min' => $i('NOC_SEC_MAX_LATE_MIN', $d['max_late_min'], 5, 10080),
            'summary' => $b('NOC_SEC_SUMMARY', $d['summary']),
        ];
    }

    /**
     * Classifica o IP de origem: 'public' | 'private' | 'none'.
     * 'private' = RFC1918, loopback, link-local, ULA, CGNAT e demais faixas reservadas (inclui IPv4 mapeado em IPv6).
     * 'none' = vazio, "-" ou invalido (nunca e publico).
     */
    public static function classifyIp(?string $raw): string
    {
        $ip = trim((string) $raw);
        if ($ip === '' || $ip === '-') {
            return 'none';
        }
        // remove escopo de interface (fe80::1%eth0) e colchetes
        $ip = trim($ip, '[]');
        $pct = strpos($ip, '%');
        if ($pct !== false) {
            $ip = substr($ip, 0, $pct);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return 'none';
        }
        // IPv4 mapeado (::ffff:a.b.c.d ou ::ffff:aabb:ccdd) -> classifica o IPv4
        $bin = inet_pton($ip);
        if ($bin === false) {
            return 'none';
        }
        if (strlen($bin) === 16 && substr($bin, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") {
            $ip = inet_ntop(substr($bin, 12)) ?: '';
            $bin = inet_pton($ip);
            if ($bin === false) {
                return 'none';
            }
        }
        if (strlen($bin) === 4) {
            $a = ord($bin[0]);
            $b = ord($bin[1]);
            if ($a === 100 && $b >= 64 && $b <= 127) {
                return 'private'; // CGNAT 100.64/10
            }
            if ($a === 169 && $b === 254) {
                return 'private'; // link-local
            }
        } else {
            $first = ord($bin[0]);
            $second = ord($bin[1]);
            if (($first & 0xfe) === 0xfc) {
                return 'private'; // ULA fc00::/7
            }
            if ($first === 0xfe && ($second & 0xc0) === 0x80) {
                return 'private'; // link-local fe80::/10
            }
            if ($bin === str_repeat("\0", 15) . "\x01" || $bin === str_repeat("\0", 16)) {
                return 'private'; // ::1 e ::
            }
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return 'private';
        }
        return 'public';
    }

    /**
     * Avalia os eventos no instante $nowUtc.
     *
     * @param list<array<string,mixed>> $events colunas: empresa, server_name, event_type, source_ip, username,
     *                                          event_timestamp, received_at (string ou DateTimeInterface; UTC)
     * @param array<string,mixed> $cfg
     * @return list<array<string,mixed>> alertas: rule, empresa, server_name, severity, title, message, dedup_key,
     *                                   window_start, window_end (ISO UTC), stats
     */
    public static function decide(array $events, DateTimeImmutable $nowUtc, array $cfg = []): array
    {
        $cfg = $cfg + self::DEFAULTS;
        $now = $nowUtc->getTimestamp();
        $maxLate = (int) $cfg['max_late_min'] * 60;

        // normaliza e descarta o que nao pode gerar alerta agora
        $ev = [];
        foreach ($events as $e) {
            $ts = self::toTs($e['event_timestamp'] ?? null);
            if ($ts === null || $ts > $now + 300) {
                continue; // sem horario ou do futuro
            }
            $rx = self::toTs($e['received_at'] ?? null) ?? $ts;
            if ($rx - $ts > $maxLate) {
                continue; // evento atrasado (reenvio/preenchimento de historico)
            }
            if ($rx > $now) {
                continue; // ainda nao recebido neste instante (usado pelo backtest)
            }
            $type = trim((string) ($e['event_type'] ?? ''));
            if ($type !== '4625' && $type !== '4740') {
                continue;
            }
            $ev[] = [
                'emp' => (string) ($e['empresa'] ?? ''),
                'srv' => (string) ($e['server_name'] ?? ''),
                'type' => $type,
                'ip' => trim((string) ($e['source_ip'] ?? '')),
                'cls' => self::classifyIp($e['source_ip'] ?? null),
                'usr' => trim((string) ($e['username'] ?? '')),
                'ts' => $ts,
            ];
        }

        $alerts = [];

        // ---- S1: conta bloqueada
        $s1 = [];
        $lookback = $now - $maxLate;
        foreach ($ev as $e) {
            if ($e['type'] !== '4740' || $e['ts'] < $lookback) {
                continue;
            }
            $k = $e['emp'] . "\0" . $e['srv'] . "\0" . mb_strtolower($e['usr']);
            if (!isset($s1[$k]) || $e['ts'] > $s1[$k]['ts']) {
                $s1[$k] = $e + ['n' => 0];
            }
            $s1[$k]['n']++;
        }
        foreach ($s1 as $e) {
            $acct = self::cleanText($e['usr'], 60);
            $key = self::key('S1', $e['emp'], $e['srv'], self::acctToken($e['usr']), $e['ts'], (int) $cfg['s1_cooldown_hours']);
            $alerts[] = [
                'rule' => 'S1',
                'empresa' => $e['emp'],
                'server_name' => $e['srv'],
                'severity' => 'high',
                'title' => 'Conta bloqueada em ' . self::cleanText($e['srv'], 60),
                'message' => 'Empresa: ' . self::cleanText($e['emp'], 60) . "\nServidor: " . self::cleanText($e['srv'], 60)
                    . "\nRegra: S1 (conta bloqueada, evento 4740)\nConta: " . ($acct !== '' ? $acct : '(nao informada)')
                    . "\nHora: " . self::fmtLocal($e['ts']),
                'dedup_key' => $key,
                'window_start' => self::iso($e['ts']),
                'window_end' => self::iso($e['ts']),
                'stats' => ['events' => $e['n']],
            ];
        }

        // ---- S2: rajada de falhas de IP publico por servidor
        $win = (int) $cfg['s2_window_min'] * 60;
        $groups = [];
        foreach ($ev as $e) {
            if ($e['type'] === '4625' && $e['cls'] === 'public' && $e['ts'] > $now - $win) {
                $groups[$e['emp'] . "\0" . $e['srv']][] = $e;
            }
        }
        foreach ($groups as $list) {
            $n = count($list);
            $sev = $n >= (int) $cfg['s2_high'] ? 'high' : ($n >= (int) $cfg['s2_medium'] ? 'medium' : null);
            if ($sev === null) {
                continue;
            }
            $emp = $list[0]['emp'];
            $srv = $list[0]['srv'];
            $newest = max(array_column($list, 'ts'));
            $oldest = min(array_column($list, 'ts'));
            $top = self::topIps($list);
            $ips = count($top['all']);
            $lines = [];
            foreach ($top['top'] as [$ip, $c]) {
                $lines[] = '  ' . $ip . ' (' . $c . 'x)';
            }
            $alerts[] = [
                'rule' => 'S2',
                'empresa' => $emp,
                'server_name' => $srv,
                'severity' => $sev,
                'title' => 'Rajada de falhas de logon em ' . self::cleanText($srv, 60),
                'message' => 'Empresa: ' . self::cleanText($emp, 60) . "\nServidor: " . self::cleanText($srv, 60)
                    . "\nRegra: S2 (falhas de IP publico, evento 4625)"
                    . "\nJanela: " . self::fmtLocal($oldest) . ' a ' . self::fmtLocal($newest)
                    . "\nFalhas: " . $n . ' de ' . $ips . ' IP(s) publico(s)'
                    . "\nMais frequentes:\n" . implode("\n", $lines),
                // severidade na chave: medium e depois high no mesmo balde geram dois avisos (escalonamento)
                'dedup_key' => self::key('S2', $emp, $srv, $sev, $newest, (int) $cfg['s2_cooldown_hours']),
                'window_start' => self::iso($oldest),
                'window_end' => self::iso($newest),
                'stats' => ['failures' => $n, 'distinct_ips' => $ips, 'top_ips' => $top['top'], 'window_min' => (int) $cfg['s2_window_min']],
            ];
        }

        // ---- S3 (opcional): varias contas do mesmo IP publico
        if (!empty($cfg['s3_enabled'])) {
            $w3 = (int) $cfg['s3_window_min'] * 60;
            $by = [];
            foreach ($ev as $e) {
                if ($e['type'] === '4625' && $e['cls'] === 'public' && $e['usr'] !== '' && $e['ts'] > $now - $w3) {
                    $by[$e['emp'] . "\0" . $e['srv'] . "\0" . $e['ip']][] = $e;
                }
            }
            foreach ($by as $list) {
                $accts = [];
                foreach ($list as $e) {
                    $accts[mb_strtolower($e['usr'])] = true;
                }
                if (count($accts) < (int) $cfg['s3_accounts']) {
                    continue;
                }
                $newest = max(array_column($list, 'ts'));
                $oldest = min(array_column($list, 'ts'));
                $emp = $list[0]['emp'];
                $srv = $list[0]['srv'];
                $ip = $list[0]['ip'];
                $alerts[] = [
                    'rule' => 'S3',
                    'empresa' => $emp,
                    'server_name' => $srv,
                    'severity' => 'medium',
                    'title' => 'Varias contas testadas do mesmo IP em ' . self::cleanText($srv, 60),
                    'message' => 'Empresa: ' . self::cleanText($emp, 60) . "\nServidor: " . self::cleanText($srv, 60)
                        . "\nRegra: S3 (spray de senhas, evento 4625)"
                        . "\nJanela: " . self::fmtLocal($oldest) . ' a ' . self::fmtLocal($newest)
                        . "\nFalhas: " . count($list) . ' em ' . count($accts) . " conta(s)\nIP: " . $ip,
                    'dedup_key' => self::key('S3', $emp, $srv, $ip, $newest, (int) $cfg['s3_cooldown_hours']),
                    'window_start' => self::iso($oldest),
                    'window_end' => self::iso($newest),
                    'stats' => ['failures' => count($list), 'distinct_accounts' => count($accts), 'top_ips' => [[$ip, count($list)]], 'distinct_ips' => 1],
                ];
            }
        }

        return $alerts;
    }

    /**
     * Simula ciclos do avaliador sobre o historico (sem enviar nada). Cada ciclo ve so o que ja tinha sido
     * recebido naquele instante; o mesmo dedup_key conta uma vez.
     *
     * @param list<array<string,mixed>> $events
     * @param array<string,mixed> $cfg
     * @return list<array<string,mixed>> alertas com a chave 'fired_at' (ISO UTC)
     */
    public static function backtest(array $events, DateTimeImmutable $fromUtc, DateTimeImmutable $toUtc, int $stepMin, array $cfg = []): array
    {
        $step = max(1, $stepMin) * 60;
        $seen = [];
        $out = [];
        $cfg = $cfg + self::DEFAULTS;
        $keep = (int) max($cfg['max_late_min'], $cfg['s2_window_min'], $cfg['s3_window_min']) * 60 + $step;
        // so o que pode gerar alerta: bloqueios e falhas de IP publico (as internas/sem IP nunca contam)
        $rel = [];
        foreach ($events as $e) {
            $ts = self::toTs($e['event_timestamp'] ?? null);
            $type = trim((string) ($e['event_type'] ?? ''));
            if ($ts === null || ($type !== '4740' && !($type === '4625' && self::classifyIp($e['source_ip'] ?? null) === 'public'))) {
                continue;
            }
            $rel[] = [$ts, $e];
        }
        usort($rel, static fn ($a, $b) => $a[0] <=> $b[0]);
        $lo = 0;
        for ($t = $fromUtc->getTimestamp(); $t <= $toUtc->getTimestamp(); $t += $step) {
            $now = (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone('UTC'));
            while ($lo < count($rel) && $rel[$lo][0] < $t - $keep) {
                $lo++;
            }
            $slice = [];
            for ($j = $lo; $j < count($rel) && $rel[$j][0] <= $t; $j++) {
                $slice[] = $rel[$j][1];
            }
            if ($slice === []) {
                continue;
            }
            foreach (self::decide($slice, $now, $cfg) as $a) {
                if (isset($seen[$a['dedup_key']])) {
                    continue;
                }
                $seen[$a['dedup_key']] = true;
                $a['fired_at'] = self::iso($t);
                $out[] = $a;
            }
        }
        return $out;
    }

    /**
     * Linhas do resumo diario (uma por servidor).
     *
     * @param list<array<string,mixed>> $grouped empresa, server_name, event_type, source_ip, n (ultimas 24 h)
     * @param list<array<string,mixed>> $lastSeen empresa, server_name, last_received_at (ISO)
     * @return list<string>
     */
    public static function summaryLines(array $grouped, array $lastSeen, DateTimeImmutable $nowUtc): array
    {
        $agg = [];
        foreach ($lastSeen as $l) {
            $agg[$l['empresa'] . "\0" . $l['server_name']] = [
                'srv' => (string) $l['server_name'], 'int' => 0, 'pub' => 0, 'none' => 0, 'lock' => 0,
                'last' => self::toTs($l['last_received_at'] ?? null),
            ];
        }
        foreach ($grouped as $g) {
            $k = $g['empresa'] . "\0" . $g['server_name'];
            $agg[$k] ??= ['srv' => (string) $g['server_name'], 'int' => 0, 'pub' => 0, 'none' => 0, 'lock' => 0, 'last' => null];
            $n = (int) $g['n'];
            if ((string) $g['event_type'] === '4740') {
                $agg[$k]['lock'] += $n;
            } elseif ((string) $g['event_type'] === '4625') {
                $cls = self::classifyIp($g['source_ip'] ?? null);
                $agg[$k][$cls === 'public' ? 'pub' : ($cls === 'private' ? 'int' : 'none')] += $n;
            }
        }
        ksort($agg);
        $lines = [];
        foreach ($agg as $a) {
            $age = $a['last'] === null ? 'nunca recebeu eventos'
                : 'ultimo evento ha ' . self::fmtAge($nowUtc->getTimestamp() - $a['last']);
            $lines[] = "\u{1F6E1}\u{FE0F} Seguranca " . self::cleanText($a['srv'], 40) . ' (24 h): falhas internas ' . $a['int']
                . ', publicas ' . $a['pub'] . ', sem IP ' . $a['none'] . ', bloqueios ' . $a['lock'] . '; ' . $age;
        }
        return $lines;
    }

    /** @param list<array<string,mixed>> $list @return array{all:array<string,int>,top:list<array{0:string,1:int}>} */
    private static function topIps(array $list): array
    {
        $c = [];
        foreach ($list as $e) {
            $c[$e['ip']] = ($c[$e['ip']] ?? 0) + 1;
        }
        uksort($c, static fn ($a, $b) => ($c[$b] <=> $c[$a]) ?: strcmp((string) $a, (string) $b));
        $top = [];
        foreach (array_slice($c, 0, 3, true) as $ip => $n) {
            $top[] = [(string) $ip, $n];
        }
        return ['all' => $c, 'top' => $top];
    }

    /** dedup_key estavel: SEC|regra|empresa|servidor|sujeito|AAAAMMDD|bloco (UTC). */
    private static function key(string $rule, string $emp, string $srv, string $subject, int $ts, int $cooldownHours): string
    {
        $cd = max(1, min(24, $cooldownHours));
        $d = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('UTC'));
        $block = intdiv((int) $d->format('G'), $cd);
        $san = static fn (string $s): string => str_replace('|', '/', mb_substr(trim($s), 0, 80));
        return 'SEC|' . $rule . '|' . $san($emp) . '|' . $san($srv) . '|' . $san($subject) . '|' . $d->format('Ymd') . '|b' . $block;
    }

    private static function acctToken(string $usr): string
    {
        return $usr === '' ? '-' : mb_strtolower($usr);
    }

    /** Texto vindo de agente: so caracteres imprimiveis, tamanho limitado (corte seguro em UTF-8). */
    public static function cleanText(string $s, int $max): string
    {
        $s = preg_replace('/[\p{C}\p{Z}]+/u', ' ', $s) ?? '';
        $s = trim($s);
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . "\u{2026}" : $s;
    }

    private static function toTs(mixed $v): ?int
    {
        if ($v instanceof DateTimeInterface) {
            return $v->getTimestamp();
        }
        if (!is_string($v) || trim($v) === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($v, new DateTimeZone('UTC')))->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    private static function iso(int $ts): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    private static function fmtLocal(int $ts): string
    {
        return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(self::TZ_DISPLAY))->format('d/m H:i');
    }

    private static function fmtAge(int $sec): string
    {
        if ($sec < 3600) {
            return max(0, intdiv($sec, 60)) . ' min';
        }
        if ($sec < 172800) {
            return intdiv($sec, 3600) . ' h';
        }
        return intdiv($sec, 86400) . ' dias';
    }
}
