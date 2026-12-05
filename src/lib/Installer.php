<?php
declare(strict_types=1);

final class Installer
{
    public const DEFECTS = [
        'nicht auffindbar',
        'Beschilderung defekt/fehlt',
        'Umpflasterung fehlt',
        'Freischneiden',
        'Straßenkappe zu tief / zu hoch',
        'Straßenkappendeckel fehlt',
        'Steg Straßenkappe abgebrochen',
        'Straßendeckel nicht zu öffnen',
        'Bolzen fehlt',
        'Innendeckel defekt / fehlt',
        'Kette defekt / fehlt',
        'schwergängig',
        'entwässert nicht',
    ];

    /** Mängel, die für alle Typen gelten (die ersten vier). Alle übrigen gelten für Unterflur und Überflur. */
    public const DEFECTS_ALL_TYPES = 4;

    /** Trägt die voreingestellten Typen und Positionen ein, soweit noch nicht vorhanden. */
    public static function seedLists(?PDO $pdo = null): void
    {
        $pdo ??= Db::pdo();
        $has = $pdo->prepare(Db::sql('SELECT COUNT(*) FROM {hydrant_types} WHERE schluessel = ?'));
        $ins = $pdo->prepare(Db::sql('INSERT INTO {hydrant_types} (schluessel, name, symbol, osm_wert, sortierung, aktiv) VALUES (?, ?, ?, ?, ?, 1)'));
        $i = 0;
        foreach (HydrantType::DEFAULTS as $key => [$name, $symbol]) {
            $i += 10;
            $has->execute([$key]);
            if ((int) $has->fetchColumn() === 0) {
                $ins->execute([$key, $name, $symbol, HydrantType::OSM_DEFAULTS[$key] ?? '', $i]);
            }
        }
        $has = $pdo->prepare(Db::sql('SELECT COUNT(*) FROM {positions} WHERE schluessel = ?'));
        $ins = $pdo->prepare(Db::sql('INSERT INTO {positions} (schluessel, name, osm_wert, sortierung, aktiv) VALUES (?, ?, ?, ?, 1)'));
        $i = 0;
        foreach (HydrantPosition::DEFAULTS as $key => $name) {
            $i += 10;
            $has->execute([$key]);
            if ((int) $has->fetchColumn() === 0) {
                $ins->execute([$key, $name, HydrantPosition::OSM_DEFAULTS[$key] ?? '', $i]);
            }
        }
    }

    /** Gesetzt, wenn unter dem Präfix eine vollständige Installation liegt, die übernommen werden kann: ['admins' => int, 'version' => int]. */
    public static ?array $adoptable = null;

    /** Hinweise nach einer erfolgreichen Einrichtung (z. B. HTTPS nicht erzwungen). @var string[] */
    public static array $notes = [];

    /** Ob die Einrichtung eine vorhandene Installation übernommen hat (statt neu anzulegen). */
    public static bool $adopted = false;

    // ---- Einrichtungscode ------------------------------------------------------
    // Beim ersten Aufruf des Einrichtungsdialogs legt die Anwendung in storage/ eine Datei mit einem zufälligen Code an.
    // Wer einrichten will, muss ihn eingeben und braucht dafür Zugriff auf den Webspace.

    public static function codeFile(): string
    {
        return STORAGE . '/setup-code.txt';
    }

    /** Liest den Code aus der Datei. @return ?string Code mit Bindestrichen oder null */
    private static function readCode(): ?string
    {
        $text = is_file(self::codeFile()) ? (string) @file_get_contents(self::codeFile()) : '';
        return preg_match('/[A-Z2-9]{5}(?:-[A-Z2-9]{5}){3}/', $text, $m) === 1 ? $m[0] : null;
    }

    /** Legt den Einrichtungscode an, falls es noch keinen gibt. @return ?string Code oder null, wenn die Datei nicht geschrieben werden kann */
    public static function ensureCode(): ?string
    {
        $code = self::readCode();
        if ($code !== null) {
            return $code;
        }
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // 32 Zeichen ohne verwechselbare (0/O, 1/I)
        $bytes = random_bytes(20);
        $raw = '';
        for ($i = 0; $i < 20; $i++) {
            $raw .= $alphabet[ord($bytes[$i]) & 31];
        }
        $code = implode('-', str_split($raw, 5));
        $text = "Einrichtungscode für die Einrichtung dieser Anwendung (wird nach der Einrichtung gelöscht):\n" . $code . "\n";
        // Exklusiv anlegen: bei gleichzeitigen Aufrufen gewinnt der erste, alle anderen lesen dessen Code.
        $fh = @fopen(self::codeFile(), 'x');
        if ($fh === false) {
            return self::readCode();
        }
        $ok = fwrite($fh, $text) !== false;
        fclose($fh);
        @chmod(self::codeFile(), 0640);
        return $ok ? $code : null;
    }

    public static function codeValid(string $input): bool
    {
        $stored = self::readCode();
        if ($stored === null) {
            return false;
        }
        $norm = static fn (string $s): string => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $s));
        return hash_equals($norm($stored), $norm($input));
    }

    /** Löscht die Datei mit dem Einrichtungscode. @return bool true, wenn sie nicht mehr existiert */
    public static function removeCode(): bool
    {
        if (is_file(self::codeFile())) {
            @unlink(self::codeFile());
        }
        return !is_file(self::codeFile());
    }

    /** @return array<int, array{label:string, ok:bool, required:bool, note:string}> */
    public static function requirements(): array
    {
        $rows = [];
        $add = static function (string $label, bool $ok, bool $required, string $note = '') use (&$rows): void {
            $rows[] = ['label' => $label, 'ok' => $ok, 'required' => $required, 'note' => $note];
        };
        $add('PHP-Version ' . PHP_VERSION . ' (mindestens 8.1)', PHP_VERSION_ID >= 80100, true);
        $add('PDO MySQL', extension_loaded('pdo_mysql'), true, 'Für die Datenbank erforderlich.');
        $add('mbstring', extension_loaded('mbstring'), true);
        $add('OpenSSL', extension_loaded('openssl'), true, 'Für verschlüsselte Einstellungen und E-Mail-Versand.');
        $add('GD (Bildverarbeitung)', extension_loaded('gd'), true, 'Für Bild-Upload und Verkleinerung erforderlich.');
        $add('fileinfo', extension_loaded('fileinfo'), false);
        $add('Ordner storage/ beschreibbar', is_writable(STORAGE), true, 'Dort liegen die Konfiguration, Bilder, Logo und Sitzungen.');
        $add('Verbindung über HTTPS', is_https(), false, 'Dringend empfohlen, sonst werden Passwörter unverschlüsselt übertragen.');
        return $rows;
    }

    public static function requirementsOk(): bool
    {
        foreach (self::requirements() as $r) {
            if ($r['required'] && !$r['ok']) {
                return false;
            }
        }
        return true;
    }

    /**
     * Fuehrt die Installation durch.
     * @return string[] Fehlermeldungen (leer bei Erfolg)
     */
    public static function run(array $in): array
    {
        $errors = [];
        self::$adoptable = null;
        self::$notes = [];
        self::$adopted = false;
        // SQLite ist nur für automatische Tests gedacht und im Browser-Installer nicht erreichbar.
        $driver = ($in['db_driver'] ?? 'mysql') === 'sqlite' && defined('HYD_ALLOW_SQLITE') ? 'sqlite' : 'mysql';

        // Übernahme: Eine vorhandene, vollständige Installation wird nur mit neuer Konfiguration versehen (kein neuer Administrator, keine Änderung der Daten).
        $adopt = ($in['adopt'] ?? '') === '1';
        $appName = trim((string) ($in['app_name'] ?? ''));
        $adminName = trim((string) ($in['admin_name'] ?? ''));
        $adminEmail = mb_strtolower(trim((string) ($in['admin_email'] ?? '')));
        $adminPass = (string) ($in['admin_pass'] ?? '');
        $baseUrl = rtrim(trim((string) ($in['base_url'] ?? '')), '/');

        if (!self::codeValid((string) ($in['setup_code'] ?? ''))) {
            $errors[] = 'Der Einrichtungscode ist falsch oder fehlt. Sie finden ihn in der Datei storage/setup-code.txt auf dem Webspace (per FTP öffnen).';
        }
        if (!$adopt) {
            if ($appName === '' || mb_strlen($appName) > 60) {
                $errors[] = 'Bitte einen Namen für die Anwendung angeben (höchstens 60 Zeichen).';
            }
            if ($adminName === '' || mb_strlen($adminName) > 120) {
                $errors[] = 'Bitte den Namen des Administrators angeben.';
            }
            if (filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
                $errors[] = 'Bitte eine gültige E-Mail-Adresse für den Administrator angeben.';
            }
            if (($p = Auth::passwordProblem($adminPass, $adminEmail)) !== null) {
                $errors[] = $p;
            } elseif ($adminPass !== (string) ($in['admin_pass2'] ?? '')) {
                $errors[] = 'Die beiden Passwörter stimmen nicht überein.';
            }
        }
        if (preg_match('#^https?://[^\s/]+(/[^\s]*)?$#i', $baseUrl) !== 1) {
            $errors[] = 'Die Basis-URL muss mit http:// oder https:// beginnen.';
        }

        // Neue, leere Datenbank: Tabellen ohne Präfix. Bestehende Datenbank: Präfix ist Pflicht.
        $existingDb = ($in['db_mode'] ?? 'new') === 'existing';
        $prefix = $existingDb ? trim((string) ($in['db_prefix'] ?? '')) : '';
        if ($existingDb && $prefix === '') {
            $errors[] = 'Für eine bestehende Datenbank ist ein Tabellen-Präfix nötig (z. B. hyd_).';
        } elseif (!Db::validPrefix($prefix)) {
            $errors[] = 'Das Tabellen-Präfix darf nur Buchstaben, Ziffern und Unterstriche enthalten (höchstens 20 Zeichen).';
        }

        $db = [
            'driver' => $driver,
            'host'   => trim((string) ($in['db_host'] ?? 'localhost')),
            'port'   => (int) (($in['db_port'] ?? '') !== '' ? $in['db_port'] : 3306),
            'name'   => trim((string) ($in['db_name'] ?? '')),
            'user'   => trim((string) ($in['db_user'] ?? '')),
            'pass'   => (string) ($in['db_pass'] ?? ''),
            'file'   => (string) ($in['db_file'] ?? ''),
        ];
        if ($driver === 'mysql' && ($db['host'] === '' || $db['name'] === '' || $db['user'] === '')) {
            $errors[] = 'Bitte Datenbank-Server, Datenbankname und Benutzer angeben.';
        }
        if (!self::requirementsOk()) {
            $errors[] = 'Nicht alle Voraussetzungen sind erfüllt (siehe oben).';
        }
        if (Config::installed()) {
            $errors[] = 'Die Anwendung ist bereits installiert.';
        }
        if ($errors) {
            return $errors;
        }

        // ---- Datenbank ------------------------------------------------------
        try {
            $pdo = Db::connect($db);
        } catch (\Throwable $e) {
            return ['Die Datenbankverbindung ist fehlgeschlagen: ' . $e->getMessage()];
        }
        // Nur die eigenen Tabellen (mit Präfix) zählen. Andere Tabellen in der Datenbank bleiben unberührt.
        Db::setPrefix($prefix);
        $existing = [];
        foreach (Db::ownTables($driver) as $table) {
            if (Db::tableExists($pdo, $driver, $table)) {
                $existing[] = $table;
            }
        }
        // Vollständig = alle Tabellen dieser Programmversion sind vorhanden. Einzelne vorhandene Tabellen führen immer zum Abbruch.
        $complete = $existing !== [] && count($existing) === count(Db::ownTables($driver));
        if ($existing && !($complete && $adopt)) {
            if ($complete) {
                $info = self::inspectInstallation($pdo);
                if ($info === null) {
                    return ['Unter diesem Präfix liegt eine Installation dieser Anwendung, sie kann aber nicht übernommen werden '
                        . '(kein aktiver Administrator vorhanden oder die Datenbank stammt von einer neueren Programmversion).'];
                }
                self::$adoptable = $info;
                return ['Unter diesem Präfix liegt bereits eine vollständige Installation dieser Anwendung. Sie können sie unten übernehmen.'];
            }
            return [$existingDb
                ? 'In der Datenbank gibt es bereits Tabellen mit diesem Präfix (z. B. ' . $existing[0] . '). Bitte ein anderes Präfix wählen.'
                : 'Die Datenbank ist nicht leer: Es gibt bereits eine Tabelle „' . $existing[0] . '“. '
                    . 'Bitte „Bestehende Datenbank mitbenutzen“ mit einem Präfix wählen oder eine leere Datenbank verwenden.'];
        }
        if ($adopt && !$complete) {
            return ['Es gibt keine vollständige Installation, die übernommen werden könnte.'];
        }
        if ($adopt && self::inspectInstallation($pdo) === null) {
            return ['Die vorhandene Installation kann nicht übernommen werden (kein aktiver Administrator vorhanden oder die Datenbank stammt von einer neueren Programmversion).'];
        }

        $appKey = base64_encode(random_bytes(32));
        $config = [
            'db_driver'   => $driver,
            'db_host'     => $db['host'],
            'db_port'     => $db['port'],
            'db_name'     => $db['name'],
            'db_user'     => $db['user'],
            'db_pass'     => $db['pass'],
            'db_file'     => $db['file'],
            'db_prefix'   => $prefix,
            'base_url'    => $baseUrl,
            'app_key'     => $appKey,
            'pretty_urls' => !empty($in['pretty_urls']),
            // HTTPS wird nur erzwungen, wenn die Basis-URL mit https:// beginnt (sonst droht eine Weiterleitungsschleife).
            'force_https' => str_starts_with($baseUrl, 'https://'),
            // Den Header X-Forwarded-Proto beachtet die Anwendung nur, wenn der Betreiber es ausdrücklich erlaubt (Proxy/Load-Balancer des Hosters).
            'trust_proxy' => ($in['trust_proxy'] ?? '') === '1',
            'timezone'    => 'Europe/Berlin',
            'debug'       => false,
        ];
        // Würde die Anwendung HTTPS nicht erkennen, entstünde mit erzwungenem HTTPS eine Weiterleitungsschleife. Dann wird nicht erzwungen, und es gibt einen Hinweis.
        $httpsSeen = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
            || ($config['trust_proxy'] && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
        if ($config['force_https'] && !$httpsSeen && PHP_SAPI !== 'cli') {
            $config['force_https'] = false;
            self::$notes[] = 'Die Weiterleitung auf HTTPS wurde nicht eingeschaltet, weil diese Seite nicht als HTTPS erkannt wurde. '
                . 'Läuft Ihr Webspace hinter einem Proxy, tragen Sie in storage/config.php \'trust_proxy\' => true und \'force_https\' => true ein.';
        }

        if ($adopt) {
            // Nur Ordner und Konfiguration; die Daten bleiben unberührt.
            if (($dirError = self::makeDirs()) !== null) {
                return [$dirError];
            }
            if (!self::writeConfig($config)) {
                return ['Die Datei storage/config.php konnte nicht geschrieben werden. Bitte Schreibrechte prüfen.'];
            }
            try {
                $pdo->prepare(Db::sql('INSERT INTO {audit_log} (created_at, user_id, user_label, action, object_type, object_id, details) VALUES (?, NULL, ?, ?, ?, NULL, ?)'))
                    ->execute([now(), 'System', 'installation_uebernommen', 'system', 'Vorhandene Installation übernommen, neue Konfigurationsdatei geschrieben']);
            } catch (\Throwable $e) {
                error_log('Hydrantenverwaltung: Protokolleintrag zur Übernahme fehlgeschlagen: ' . $e->getMessage());
            }
            self::$adopted = true;
            return [];
        }

        try {
            Db::runSchema($pdo, $driver);

            $now = now();
            $pdo->prepare(Db::sql('INSERT INTO {users} (name, email, password_hash, rolle, aktiv, created_at) VALUES (?, ?, ?, ?, 1, ?)'))
                ->execute([$adminName, $adminEmail, password_hash($adminPass, PASSWORD_DEFAULT), 'admin', $now]);

            $set = $pdo->prepare(Db::sql('INSERT INTO {settings} (skey, svalue) VALUES (?, ?)'));
            $set->execute(['app_name', $appName]);
            foreach (['color_primary', 'color_header', 'color_bg', 'show_pressure', 'show_flow', 'show_position'] as $k) {
                $set->execute([$k, Settings::DEFAULTS[$k]]);
            }
            $set->execute(['schema_version', (string) Migrator::LATEST]);

            self::seedLists($pdo);

            $def = $pdo->prepare(Db::sql('INSERT INTO {defect_types} (name, sortierung, aktiv, gilt_fuer) VALUES (?, ?, 1, ?)'));
            foreach (self::DEFECTS as $i => $name) {
                $def->execute([$name, ($i + 1) * 10, $i < self::DEFECTS_ALL_TYPES ? 'unterflur,ueberflur,saugbrunnen' : 'unterflur,ueberflur']);
            }
        } catch (\Throwable $e) {
            Db::dropSchema($pdo, $driver);
            return ['Die Datenbank konnte nicht eingerichtet werden: ' . $e->getMessage()];
        }

        // ---- Ordner und Konfiguration --------------------------------------
        if (($dirError = self::makeDirs()) !== null) {
            Db::dropSchema($pdo, $driver);
            return [$dirError];
        }
        if (!self::writeConfig($config)) {
            Db::dropSchema($pdo, $driver);
            return ['Die Datei storage/config.php konnte nicht geschrieben werden. Bitte Schreibrechte prüfen.'];
        }

        return [];
    }

    /** Prüft eine vorhandene Installation auf Übernehmbarkeit. @return ?array{admins:int, version:int} null, wenn nicht übernehmbar */
    private static function inspectInstallation(PDO $pdo): ?array
    {
        try {
            $admins = (int) $pdo->query(Db::sql("SELECT COUNT(*) FROM {users} WHERE rolle = 'admin' AND aktiv = 1 AND password_hash IS NOT NULL"))->fetchColumn();
            $stmt = $pdo->prepare(Db::sql('SELECT svalue FROM {settings} WHERE skey = ?'));
            $stmt->execute(['schema_version']);
            $version = (int) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return null;
        }
        return $admins > 0 && $version <= Migrator::LATEST ? ['admins' => $admins, 'version' => $version] : null;
    }

    /** @return ?string Fehlermeldung oder null */
    private static function makeDirs(): ?string
    {
        foreach (['images', 'thumbs', 'branding', 'import', 'tmp', 'sessions'] as $dir) {
            $path = STORAGE . '/' . $dir;
            if (!is_dir($path) && !@mkdir($path, 0755, true)) {
                return 'Der Ordner storage/' . $dir . ' konnte nicht angelegt werden. Bitte Schreibrechte prüfen.';
            }
        }
        return null;
    }

    private static function writeConfig(array $config): bool
    {
        $php = "<?php\nif (!defined('SRC')) { http_response_code(403); exit; }\nreturn " . var_export($config, true) . ";\n";
        if (@file_put_contents(Config::file(), $php, LOCK_EX) === false) {
            return false;
        }
        @chmod(Config::file(), 0640);
        return true;
    }
}
