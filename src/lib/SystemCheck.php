<?php
declare(strict_types=1);

/**
 * Prüfungen für die Systemseite (nur Admin): die Prüfungen des Installers im laufenden Betrieb, dazu Datenbank, Zeit,
 * erkannte Besucheradresse, Proxy-Header, E-Mail und Sicherheitsdateien. Gezeigt werden nur Zustände, nie Geheimnisse
 * (keine Zugangsdaten, keine Schlüssel, kein Passwort, keine Datenbank-Adresse).
 */
final class SystemCheck
{
    /** @return array<int, array{title:string, rows:array<int, array{label:string, status:string, note:string}>}> status: ok | warn | bad | info */
    public static function run(): array
    {
        return [
            ['title' => 'Server und PHP', 'rows' => self::server()],
            ['title' => 'Datenbank', 'rows' => self::database()],
            ['title' => 'Zeit', 'rows' => self::time()],
            ['title' => 'Besucheradresse und Proxy', 'rows' => self::visitor()],
            ['title' => 'E-Mail-Versand', 'rows' => self::mail()],
            ['title' => 'Sicherheit', 'rows' => self::security()],
        ];
    }

    /** Anzahl der Zeilen je Status, z. B. für eine Zusammenfassung. @return array{ok:int, warn:int, bad:int} */
    public static function summary(array $sections): array
    {
        $n = ['ok' => 0, 'warn' => 0, 'bad' => 0];
        foreach ($sections as $s) {
            foreach ($s['rows'] as $r) {
                if (isset($n[$r['status']])) {
                    $n[$r['status']]++;
                }
            }
        }
        return $n;
    }

    private static function row(string $label, string $status, string $note = ''): array
    {
        return ['label' => $label, 'status' => $status, 'note' => $note];
    }

    /** Wert aus einem Header für die Anzeige: gekürzt, nur druckbare Zeichen. */
    private static function shown(?string $v): string
    {
        $v = (string) preg_replace('/[^\x20-\x7E]/', '?', (string) $v);
        return $v === '' ? '(nicht vorhanden)' : substr($v, 0, 120);
    }

    private static function server(): array
    {
        $rows = [];
        foreach (Installer::requirements() as $r) {
            // „Verbindung über HTTPS“ gehört zu den Pflichtprüfungen des Betriebs, nicht nur der Einrichtung
            $rows[] = self::row($r['label'], $r['ok'] ? 'ok' : ($r['required'] ? 'bad' : 'warn'), $r['ok'] ? '' : $r['note']);
        }
        $sub = [];
        foreach (['images', 'thumbs', 'branding', 'import', 'tmp', 'sessions'] as $dir) {
            if (!is_dir(STORAGE . '/' . $dir) || !is_writable(STORAGE . '/' . $dir)) {
                $sub[] = 'storage/' . $dir;
            }
        }
        $rows[] = self::row('Unterordner von storage/ vorhanden und beschreibbar', $sub === [] ? 'ok' : 'bad', $sub === [] ? '' : 'Fehlt oder nicht beschreibbar: ' . implode(', ', $sub));

        if (extension_loaded('gd')) {
            $info = gd_info();
            $fmt = [];
            foreach (['JPEG Support' => 'JPEG', 'PNG Support' => 'PNG', 'WebP Support' => 'WebP', 'GIF Read Support' => 'GIF'] as $key => $name) {
                if (!empty($info[$key])) {
                    $fmt[] = $name;
                }
            }
            $rows[] = self::row('Bildformate, die GD lesen kann', in_array('JPEG', $fmt, true) && in_array('PNG', $fmt, true) ? 'ok' : 'warn', implode(', ', $fmt));
        }
        $rows[] = self::row('Upload-Grenzen des Servers', 'info', 'Datei: ' . ini_get('upload_max_filesize') . ', Anfrage gesamt: ' . ini_get('post_max_size')
            . ', Dateien je Anfrage: ' . ini_get('max_file_uploads') . ', Speicher: ' . ini_get('memory_limit'));
        return $rows;
    }

    private static function database(): array
    {
        $rows = [];
        try {
            $pdo = Db::pdo();
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $pdo->query('SELECT 1');
            $rows[] = self::row('Verbindung zur Datenbank', 'ok');
            $version = $driver === 'sqlite' ? 'SQLite ' . (string) Db::val('SELECT sqlite_version()') : (string) Db::val('SELECT VERSION()');
            $rows[] = self::row('Datenbank-Server', 'info', substr($version, 0, 60));
        } catch (\Throwable $e) {
            $rows[] = self::row('Verbindung zur Datenbank', 'bad', 'Die Verbindung ist fehlgeschlagen (Einzelheiten im Server-Log).');
            error_log('Hydrantenverwaltung: Systemseite, Datenbank: ' . $e->getMessage());
            return $rows;
        }
        $current = (int) Settings::get('schema_version');
        $rows[] = self::row('Datenbank-Version', $current === Migrator::LATEST ? 'ok' : 'warn', 'Version ' . $current . ' von ' . Migrator::LATEST
            . ($current === Migrator::LATEST ? '' : ' (das Update läuft beim nächsten Seitenaufruf)'));
        $prefix = Db::prefix();
        $rows[] = self::row('Tabellen-Präfix', 'info', $prefix === '' ? '(keines)' : $prefix);
        return $rows;
    }

    private static function time(): array
    {
        $rows = [];
        $rows[] = self::row('Zeitzone der Anwendung', 'info', date_default_timezone_get());
        $rows[] = self::row('Serverzeit (Anwendung)', 'info', date('d.m.Y H:i:s'));
        try {
            if ((string) Db::pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $dbTime = strtotime((string) Db::val('SELECT NOW()'));
                if ($dbTime !== false) {
                    $diff = abs($dbTime - time());
                    $rows[] = self::row('Zeit der Datenbank', $diff <= 120 ? 'ok' : 'warn', date('d.m.Y H:i:s', $dbTime)
                        . ($diff <= 120 ? '' : ' (weicht um ' . (int) round($diff / 60) . ' Minuten ab; abgelaufene Links und Sperren können dadurch falsch berechnet werden)'));
                }
            }
        } catch (\Throwable $e) {
            // Die Zeit der Datenbank ist nur eine Zusatzinformation.
        }
        return $rows;
    }

    private static function visitor(): array
    {
        $rows = [];
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $rows[] = self::row('Erkannte Besucheradresse (Anmeldesperren, Protokoll)', 'info', self::shown(client_ip()));
        $rows[] = self::row('Verbindung wird als HTTPS erkannt', is_https() ? 'ok' : 'warn', is_https() ? '' : 'Die Anwendung sieht diese Verbindung als unverschlüsselt. Passwörter würden im Klartext übertragen.');
        $fwdProto = (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
        $fwdFor = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        $rows[] = self::row('Header X-Forwarded-Proto bei dieser Anfrage', 'info', self::shown($fwdProto));
        $rows[] = self::row('Header X-Forwarded-For bei dieser Anfrage', 'info', self::shown($fwdFor));
        $rows[] = self::row('Header X-Real-IP bei dieser Anfrage', 'info', self::shown((string) ($_SERVER['HTTP_X_REAL_IP'] ?? '')));
        $trust = Config::get('trust_proxy') === true;
        $rows[] = self::row('Proxy-Header beachten (trust_proxy in storage/config.php)', 'info', $trust ? 'ja' : 'nein');
        if ($fwdProto !== '' && !$trust && strtolower($fwdProto) === 'https' && !is_https()) {
            $rows[] = self::row('Proxy erkannt, aber nicht freigegeben', 'warn',
                'Der Webspace liegt offenbar hinter einem Proxy. Soll die Anwendung HTTPS daran erkennen, tragen Sie in storage/config.php \'trust_proxy\' => true ein.');
        }
        if ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false && ($fwdFor !== '' || $fwdProto !== '')) {
            $rows[] = self::row('Alle Besucher mit derselben internen Adresse', 'warn',
                'Die Adresse ' . self::shown($remote) . ' ist eine interne Adresse. Hinter einem Proxy zählen die Sperren gegen Passwort-Raten dann für alle Besucher gemeinsam.');
        }
        return $rows;
    }

    private static function mail(): array
    {
        $rows = [];
        $host = trim((string) Settings::get('mail_host'));
        $from = trim((string) Settings::get('mail_from'));
        $rows[] = self::row('Mailserver eingetragen', $host !== '' ? 'ok' : 'warn', $host !== '' ? '' : 'Ohne Mailserver zeigt die Anwendung Einladungs- und Passwort-Links nur dem Administrator an.');
        $rows[] = self::row('Absenderadresse eingetragen', $from !== '' ? 'ok' : 'warn');
        $enc = (string) Settings::get('mail_pass_enc');
        if ($enc !== '') {
            $readable = Crypto::decrypt($enc) !== '';
            $rows[] = self::row('Gespeichertes SMTP-Passwort lesbar', $readable ? 'ok' : 'bad',
                $readable ? '' : 'Das Passwort lässt sich mit dem geheimen Schlüssel dieser Konfiguration nicht entschlüsseln (z. B. nach einer Übernahme der Installation). Bitte unter „Einstellungen“ neu eingeben.');
        } else {
            $rows[] = self::row('SMTP-Passwort', 'info', 'nicht gespeichert');
        }
        $rows[] = self::row('Testmail', 'info', 'Der Versand lässt sich unter „Einstellungen“ mit „Testmail senden“ prüfen.');
        return $rows;
    }

    private static function security(): array
    {
        $rows = [];
        $rows[] = self::row('Installationsdatei install.php gelöscht', is_file(APP_ROOT . '/install.php') ? 'warn' : 'ok',
            is_file(APP_ROOT . '/install.php') ? 'Die Datei wird nicht mehr gebraucht. Bitte per FTP löschen.' : '');
        $rows[] = self::row('Datei mit dem Einrichtungscode gelöscht', is_file(Installer::codeFile()) ? 'warn' : 'ok',
            is_file(Installer::codeFile()) ? 'storage/setup-code.txt wird nicht mehr gebraucht. Bitte per FTP löschen.' : '');
        $rows[] = self::row('Debug-Modus aus', Config::get('debug') ? 'warn' : 'ok', Config::get('debug') ? 'Technische Fehlermeldungen sind im Browser sichtbar. Im Betrieb auf false stellen.' : '');
        $base = (string) Config::get('base_url', '');
        $rows[] = self::row('Basis-URL mit https://', str_starts_with($base, 'https://') ? 'ok' : 'warn', str_starts_with($base, 'https://') ? '' : 'Links in E-Mails führen sonst auf eine unverschlüsselte Adresse.');
        $rows[] = self::row('Weiterleitung auf HTTPS', Config::get('force_https') ? 'ok' : 'warn', Config::get('force_https') ? '' : 'Nicht eingeschaltet (force_https in storage/config.php).');
        $rows[] = self::row('Geheimer Schlüssel vorhanden', strlen((string) Config::get('app_key', '')) >= 32 ? 'ok' : 'bad');
        $rows[] = self::row('Hinweis zu storage/ und src/', 'info', 'Auf einem Apache-Server sperrt die .htaccess diese Ordner. Bei anderen Servern (z. B. nginx) muss der Zugriff in der Server-Konfiguration gesperrt sein (siehe README).');
        return $rows;
    }
}
