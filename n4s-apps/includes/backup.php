<?php
/**
 * Backup und Wiederherstellung (Funktion „Backup“, ab 2.45.0).
 *
 * Sicherung in Schritten (Zeitbudget je Schritt), damit auch große Seiten nicht in Zeitgrenzen laufen:
 * Datenbank (in Teilen zu 8 MB, gzip, optional AES-256-GCM verschlüsselt), Plugins, Themes, Uploads, weitere Dateien in wp-content
 * und Kerndateien (wp-config.php, .htaccess) als ZIP-Teile. Zeitpläne über WP-Cron (Dateien und Datenbank getrennt), Aufbewahrung,
 * Speicherziele (lokal, FTP/FTPS, WebDAV, S3-kompatibel, E-Mail), Sicherung vor Updates, Berichte per Mail, Wiederherstellung
 * einzelner Teile mit Adress-Anpassung (Suchen und Ersetzen, auch in serialisierten Daten) und Import/Download/Löschen.
 * Der Zustand eines laufenden Auftrags liegt in der Datei job.json im Sicherungsordner (nicht in der Datenbank, damit eine
 * Wiederherstellung ihn nicht überschreibt).
 */

defined( 'ABSPATH' ) || exit;

/* ------------------------------------------------------------------ Einstellungen */

function n4s_bk_defaults() {
	return array(
		'files_every' => 'off',
		'files_time'  => '03:00',
		'files_keep'  => 2,
		'db_every'    => 'off',
		'db_time'     => '03:30',
		'db_keep'     => 5,
		'keep_days'   => 0,
		'file_parts'  => array( 'plugins' => 1, 'themes' => 1, 'uploads' => 1, 'others' => 1, 'core' => 0 ),
		'all_tables'  => 0,
		'exclude'     => "cache\nupgrade\nupdraft\nai1wm-backups\nwpvividbackups\nbackwpup*\n*.log",
		'encrypt'     => '',
		'pre_update'  => 0,
		'keep_local'  => 1,
		'split_mb'    => 200,
		'mail'        => '',
		'mail_when'   => 'error',
		'targets'     => array(),
		'full_keep'   => 3,
		'maint_restore' => 1,
		'maint_backup'  => 0,
		'maint_pre'     => 0,
	);
}

function n4s_bk_opt() {
	$o = get_option( 'n4s_backup', array() );
	$o = is_array( $o ) ? $o : array();
	$d = n4s_bk_defaults();
	$r = array_merge( $d, $o );
	$r['file_parts'] = array_merge( $d['file_parts'], is_array( $r['file_parts'] ) ? $r['file_parts'] : array() );
	$r['targets']    = is_array( $r['targets'] ) ? $r['targets'] : array();
	return $r;
}

/** Zeitpläne: Schlüssel => [ Name, WP-Cron-Name, Sekunden ]. */
function n4s_bk_intervals() {
	return array(
		'off'    => array( n4s_t( 'Aus', 'Off' ), '', 0 ),
		'2h'     => array( n4s_t( 'Alle 2 Stunden', 'Every 2 hours' ), 'n4s_bk_2h', 2 * HOUR_IN_SECONDS ),
		'4h'     => array( n4s_t( 'Alle 4 Stunden', 'Every 4 hours' ), 'n4s_bk_4h', 4 * HOUR_IN_SECONDS ),
		'8h'     => array( n4s_t( 'Alle 8 Stunden', 'Every 8 hours' ), 'n4s_bk_8h', 8 * HOUR_IN_SECONDS ),
		'12h'    => array( n4s_t( 'Alle 12 Stunden', 'Every 12 hours' ), 'n4s_bk_12h', 12 * HOUR_IN_SECONDS ),
		'daily'  => array( n4s_t( 'Täglich', 'Daily' ), 'n4s_bk_daily', DAY_IN_SECONDS ),
		'weekly' => array( n4s_t( 'Wöchentlich', 'Weekly' ), 'n4s_bk_weekly', WEEK_IN_SECONDS ),
		'2weeks' => array( n4s_t( 'Alle 2 Wochen', 'Every 2 weeks' ), 'n4s_bk_2weeks', 2 * WEEK_IN_SECONDS ),
		'month'  => array( n4s_t( 'Monatlich', 'Monthly' ), 'n4s_bk_month', 30 * DAY_IN_SECONDS ),
	);
}

add_filter(
	'cron_schedules',
	function ( $s ) {
		foreach ( n4s_bk_intervals() as $i ) {
			if ( '' !== $i[1] ) {
				$s[ $i[1] ] = array( 'interval' => $i[2], 'display' => $i[0] );
			}
		}
		return $s;
	}
);

/** Bestandteile mit Namen. */
function n4s_bk_part_names() {
	return array(
		'db'      => n4s_t( 'Datenbank', 'Database' ),
		'plugins' => 'Plugins',
		'themes'  => 'Themes',
		'uploads' => n4s_t( 'Uploads (Mediathek)', 'Uploads (media library)' ),
		'others'  => n4s_t( 'Weitere Dateien in wp-content', 'Other files in wp-content' ),
		'core'    => n4s_t( 'Kerndateien (wp-config.php, .htaccess)', 'Core files (wp-config.php, .htaccess)' ),
	);
}

/* ------------------------------------------------------------------ Ordner und Dateien */

/** Sicherungsordner in wp-content mit zufälligem Namen, gegen Abruf geschützt. */
function n4s_bk_dir( $create = true ) {
	$name = get_option( 'n4s_backup_dir', '' );
	if ( ! is_string( $name ) || ! preg_match( '/^n4s-backups-[a-f0-9]{12}$/', $name ) ) {
		// Option fehlt (z. B. während einer Wiederherstellung der Datenbank): vorhandenen Ordner weiterverwenden.
		$found = glob( rtrim( WP_CONTENT_DIR, '/\\' ) . '/n4s-backups-*', GLOB_ONLYDIR );
		if ( $found && preg_match( '/^n4s-backups-[a-f0-9]{12}$/', basename( $found[0] ) ) ) {
			$name = basename( $found[0] );
		} else {
			$name = 'n4s-backups-' . bin2hex( random_bytes( 6 ) );
		}
		update_option( 'n4s_backup_dir', $name, false );
	}
	$dir = rtrim( WP_CONTENT_DIR, '/\\' ) . '/' . $name;
	if ( $create ) {
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$guards = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "Require all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
			'web.config' => '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>',
		);
		foreach ( $guards as $f => $c ) {
			if ( is_dir( $dir ) && ! file_exists( $dir . '/' . $f ) ) {
				file_put_contents( $dir . '/' . $f, $c ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}
	return $dir;
}

function n4s_bk_roots() {
	$up = wp_upload_dir( null, false );
	return array(
		'plugins' => rtrim( WP_PLUGIN_DIR, '/\\' ),
		'themes'  => rtrim( get_theme_root(), '/\\' ),
		'uploads' => rtrim( $up['basedir'], '/\\' ),
		'others'  => rtrim( WP_CONTENT_DIR, '/\\' ),
		'core'    => rtrim( ABSPATH, '/\\' ),
	);
}

function n4s_bk_size( $b ) {
	$b = (float) $b;
	foreach ( array( 'B', 'KB', 'MB', 'GB' ) as $u ) {
		if ( $b < 1024 || 'GB' === $u ) {
			return ( 'B' === $u ? (int) $b : number_format_i18n( $b, 1 ) ) . ' ' . $u;
		}
		$b /= 1024;
	}
	return '';
}

/** Ausschluss: Muster (je Zeile) gegen den ganzen relativen Pfad und gegen jeden Pfadteil. */
function n4s_bk_excluded( $rel, $patterns ) {
	$parts = explode( '/', $rel );
	foreach ( $patterns as $p ) {
		if ( '' === $p ) {
			continue;
		}
		if ( fnmatch( $p, $rel ) ) {
			return true;
		}
		foreach ( $parts as $seg ) {
			if ( fnmatch( $p, $seg ) ) {
				return true;
			}
		}
	}
	return false;
}

/* ------------------------------------------------------------------ Auftrag (Zustand in job.json) */

function n4s_bk_job_get() {
	$f = n4s_bk_dir( false ) . '/job.json';
	if ( ! is_file( $f ) ) {
		return null;
	}
	$j = json_decode( (string) file_get_contents( $f ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	return is_array( $j ) ? $j : null;
}

function n4s_bk_job_put( $j ) {
	$j['updated'] = time();
	if ( isset( $j['log'] ) && count( $j['log'] ) > 300 ) {
		$j['log'] = array_slice( $j['log'], -300 );
	}
	file_put_contents( n4s_bk_dir() . '/job.json', wp_json_encode( $j ), LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
}

function n4s_bk_log( &$job, $text, $level = 'info' ) {
	$job['log'][] = array( time(), $level, (string) $text );
	if ( 'warn' === $level || 'error' === $level ) {
		$job['warn'] = isset( $job['warn'] ) ? $job['warn'] + 1 : 1;
	}
}

/** Läuft ein Auftrag? (Ein seit 30 Minuten unveränderter gilt als abgestürzt.) */
function n4s_bk_running() {
	$j = n4s_bk_job_get();
	if ( $j && 'running' === $j['state'] && time() - (int) $j['updated'] >= 1800 ) {
		// Abgestürzt oder liegen geblieben: beenden, damit nichts hängt (auch der Wartungsmodus wird wieder ausgeschaltet).
		$j['state'] = 'error';
		$j['error'] = n4s_t( 'Der Auftrag wurde nicht beendet (abgebrochen oder abgestürzt).', 'The job did not finish (aborted or crashed).' );
		n4s_bk_log( $j, $j['error'], 'error' );
		n4s_bk_job_end( $j );
		n4s_bk_job_put( $j );
		return null;
	}
	return ( $j && 'running' === $j['state'] ) ? $j : null;
}

/** Kurzfassung für Oberfläche und Werkzeuge. */
function n4s_bk_summary( $j ) {
	if ( ! $j ) {
		return array( 'state' => 'none' );
	}
	$n    = max( 1, count( $j['phases'] ) );
	$frac = isset( $j['ctx']['frac'] ) ? (float) $j['ctx']['frac'] : 0;
	$pct  = 'running' === $j['state'] ? min( 99, (int) round( 100 * ( $j['ph'] + $frac ) / $n ) ) : ( 'done' === $j['state'] ? 100 : (int) round( 100 * $j['ph'] / $n ) );
	$ph   = isset( $j['phases'][ $j['ph'] ] ) ? $j['phases'][ $j['ph'] ] : '';
	return array(
		'state'   => $j['state'],
		'type'    => $j['type'],
		'id'      => $j['id'],
		'label'   => n4s_bk_phase_label( $ph, $j['type'] ),
		'percent' => $pct,
		'warn'    => isset( $j['warn'] ) ? (int) $j['warn'] : 0,
		'error'   => isset( $j['error'] ) ? $j['error'] : '',
		'log'     => array_slice( $j['log'], -8 ),
		'trigger' => isset( $j['trigger'] ) ? $j['trigger'] : '',
		'token'   => isset( $j['token'] ) ? $j['token'] : '',
	);
}

function n4s_bk_phase_label( $ph, $type = 'backup' ) {
	$a    = explode( ':', $ph . ':' );
	$name = $a[0];
	$part = $a[1];
	$pn   = n4s_bk_part_names();
	$part = isset( $pn[ $part ] ) ? $pn[ $part ] : $part;
	$map  = array(
		'db'      => n4s_t( 'Datenbank sichern', 'Backing up the database' ),
		'encrypt' => n4s_t( 'Datenbank verschlüsseln', 'Encrypting the database' ),
		'list'    => n4s_t( 'Dateien erfassen: ', 'Collecting files: ' ) . $part,
		'zip'     => n4s_t( 'Dateien packen: ', 'Packing files: ' ) . $part,
		'sums'    => n4s_t( 'Prüfsummen berechnen', 'Calculating checksums' ),
		'upload'  => n4s_t( 'Auf Speicherziele übertragen', 'Sending to storage targets' ),
		'retain'  => n4s_t( 'Alte Sicherungen aufräumen', 'Cleaning up old backups' ),
		'report'  => n4s_t( 'Bericht senden', 'Sending the report' ),
		'fetch'   => n4s_t( 'Fehlende Dateien holen', 'Fetching missing files' ),
		'rdb'     => n4s_t( 'Datenbank wiederherstellen', 'Restoring the database' ),
		'prefix'  => n4s_t( 'Tabellenpräfix anpassen', 'Adjusting the table prefix' ),
		'sr'      => n4s_t( 'Adressen ersetzen', 'Replacing addresses' ),
		'rfiles'  => n4s_t( 'Dateien wiederherstellen: ', 'Restoring files: ' ) . $part,
		'finish'  => n4s_t( 'Abschließen', 'Finishing' ),
	);
	return isset( $map[ $name ] ) ? $map[ $name ] : $ph;
}

/** Neuen Sicherungsauftrag anlegen. $parts: Liste aus db, plugins, themes, uploads, others, core. */
function n4s_bk_start_backup( $parts, $trigger = 'manual', $extra = array() ) {
	if ( n4s_bk_running() ) {
		return new WP_Error( 'n4s_bk_busy', n4s_t( 'Es läuft bereits ein Auftrag.', 'A job is already running.' ) );
	}
	$names = n4s_bk_part_names();
	$full  = ! empty( $extra['full'] );
	if ( $full ) { // Vollbackup: alles, auch Kerndateien und alle Tabellen der Datenbank
		$parts = array_keys( $names );
	}
	$parts = array_values( array_intersect( array_keys( $names ), (array) $parts ) );
	if ( ! $parts ) {
		return new WP_Error( 'n4s_bk_none', n4s_t( 'Bitte mindestens einen Bestandteil wählen.', 'Please choose at least one part.' ) );
	}
	if ( ! n4s_bk_dir() || ! is_dir( n4s_bk_dir( false ) ) || ! wp_is_writable( n4s_bk_dir( false ) ) ) {
		return new WP_Error( 'n4s_bk_dir', n4s_t( 'Der Sicherungsordner in wp-content ist nicht beschreibbar.', 'The backup folder in wp-content is not writable.' ) );
	}
	$o      = n4s_bk_opt();
	$phases = array();
	foreach ( $parts as $p ) {
		if ( 'db' === $p ) {
			$phases[] = 'db';
			if ( '' !== (string) $o['encrypt'] ) {
				$phases[] = 'encrypt';
			}
		} else {
			$phases[] = 'list:' . $p;
			$phases[] = 'zip:' . $p;
		}
	}
	$phases[] = 'sums';
	if ( $o['targets'] ) {
		$phases[] = 'upload';
	}
	$phases[] = 'retain';
	$phases[] = 'report';
	$id       = gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 2 ) );
	$job      = array(
		'type'    => 'backup',
		'id'      => $id,
		'state'   => 'running',
		'trigger' => $trigger,
		'label'   => isset( $extra['label'] ) ? (string) $extra['label'] : ( $full ? n4s_t( 'Vollbackup', 'Full backup' ) : '' ),
		'full'    => $full ? 1 : 0,
		'started' => time(),
		'parts'   => $parts,
		'only'    => isset( $extra['only'] ) ? $extra['only'] : array(),
		'phases'  => $phases,
		'ph'      => 0,
		'ctx'     => array(),
		'files'   => array(),
		'log'     => array(),
		'warn'    => 0,
		'chain'   => isset( $extra['chain'] ) ? $extra['chain'] : null,
		'token'   => bin2hex( random_bytes( 16 ) ),
	);
	n4s_bk_maint_start( $job );
	n4s_bk_log( $job, sprintf( n4s_t( 'Sicherung %s gestartet', 'Backup %s started' ), $id ) );
	n4s_bk_job_put( $job );
	n4s_bk_schedule_tick( 60 );
	return $job;
}

function n4s_bk_schedule_tick( $delay ) {
	if ( ! wp_next_scheduled( 'n4s_backup_tick' ) ) {
		wp_schedule_single_event( time() + $delay, 'n4s_backup_tick' );
	}
}

/** Zeitbudget je Schritt in Sekunden. */
function n4s_bk_budget() {
	$max = (int) ini_get( 'max_execution_time' );
	return ( $max > 0 ) ? max( 5, min( 20, $max - 8 ) ) : 20;
}

/** Einen Schritt (Zeitbudget) des laufenden Auftrags ausführen. Gibt die Kurzfassung zurück. */
function n4s_bk_run( $budget = 0 ) {
	$dir = n4s_bk_dir();
	$lk  = fopen( $dir . '/job.lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	if ( ! $lk || ! flock( $lk, LOCK_EX | LOCK_NB ) ) {
		$s         = n4s_bk_summary( n4s_bk_job_get() );
		$s['busy'] = 1;
		return $s;
	}
	ignore_user_abort( true );
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
	$job = n4s_bk_job_get();
	if ( $job && 'running' === $job['state'] ) {
		// Wurde der vorige Aufruf mitten in einem Schritt beendet (PHP-Fehler, Zeitgrenze), steht noch „active“: dreimal
		// hintereinander im selben Schritt heißt Absturz, dann endet der Auftrag mit einer klaren Meldung statt ewig zu hängen.
		if ( ! empty( $job['active'] ) ) {
			$job['crash'] = ( isset( $job['crash'] ) ? (int) $job['crash'] : 0 ) + 1;
			$cur          = isset( $job['phases'][ $job['ph'] ] ) ? $job['phases'][ $job['ph'] ] : '';
			n4s_bk_log( $job, sprintf( n4s_t( 'Der Schritt „%s“ wurde unterbrochen (Versuch %d).', 'The step "%s" was interrupted (attempt %d).' ), n4s_bk_phase_label( $cur, $job['type'] ), $job['crash'] ), 'warn' );
			if ( $job['crash'] >= 3 ) {
				$job['state'] = 'error';
				$job['error'] = sprintf( n4s_t( 'Der Schritt „%s“ ist mehrfach abgestürzt. Bitte das PHP-Fehlerprotokoll des Servers prüfen.', 'The step "%s" crashed repeatedly. Please check the server\'s PHP error log.' ), n4s_bk_phase_label( $cur, $job['type'] ) );
				n4s_bk_log( $job, $job['error'], 'error' );
			}
		}
		if ( 'running' === $job['state'] ) {
			$job['active'] = 1;
			n4s_bk_job_put( $job );
		}
		$end = microtime( true ) + ( $budget > 0 ? $budget : n4s_bk_budget() );
		while ( 'running' === $job['state'] && microtime( true ) < $end ) {
			if ( $job['ph'] >= count( $job['phases'] ) ) {
				$job['state'] = 'done';
				break;
			}
			$a   = explode( ':', $job['phases'][ $job['ph'] ] . ':' );
			$fn  = 'n4s_bk_ph_' . $a[0];
			$res = function_exists( $fn ) ? $fn( $job, $end, $a[1] ) : new WP_Error( 'n4s_bk_ph', 'unknown phase ' . $a[0] );
			if ( is_wp_error( $res ) ) {
				$job['state'] = 'error';
				$job['error'] = $res->get_error_message();
				n4s_bk_log( $job, $job['error'], 'error' );
				break;
			}
			if ( true === $res ) {
				++$job['ph'];
				$job['ctx'] = array();
				if ( $job['ph'] >= count( $job['phases'] ) ) {
					$job['state'] = 'done';
				}
			}
		}
		if ( in_array( $job['state'], array( 'done', 'error' ), true ) ) {
			n4s_bk_job_end( $job );
		}
		$job['active'] = 0;
		if ( 'running' === $job['state'] ) {
			$job['crash'] = 0; // der Schritt ist durchgelaufen
		}
		n4s_bk_job_put( $job );
	}
	flock( $lk, LOCK_UN );
	fclose( $lk ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	$out = n4s_bk_summary( $job );
	// Folgeauftrag (Sicherung vor Wiederherstellung): nach erfolgreichem Ende die Wiederherstellung starten.
	if ( $job && 'backup' === $job['type'] && 'done' === $job['state'] && ! empty( $job['chain'] ) && empty( $job['chained'] ) ) {
		$job['chained'] = 1;
		n4s_bk_job_put( $job );
		$r = n4s_bk_start_restore( $job['chain']['set'], $job['chain']['parts'], $job['chain']['opts'] );
		if ( is_wp_error( $r ) ) {
			$out['state'] = 'error';
			$out['error'] = $r->get_error_message();
		} else {
			$out          = n4s_bk_summary( $r );
			$out['next']  = 1;
		}
	}
	return $out;
}

/** Ende eines Auftrags: bei Fehler aufräumen, Eintrag in den Aktivitäten. */
function n4s_bk_job_end( &$job ) {
	$ok = 'done' === $job['state'];
	if ( 'backup' === $job['type'] ) {
		if ( ! $ok ) {
			foreach ( glob( n4s_bk_dir() . '/' . $job['id'] . '-*' ) ?: array() as $f ) {
				wp_delete_file( $f );
			}
		}
		$txt = $ok ? sprintf( n4s_t( 'Backup erstellt: %s', 'Backup created: %s' ), $job['id'] ) : sprintf( n4s_t( 'Backup fehlgeschlagen: %s', 'Backup failed: %s' ), isset( $job['error'] ) ? $job['error'] : '' );
	} else {
		$txt = $ok ? sprintf( n4s_t( 'Wiederherstellung abgeschlossen: %s', 'Restore finished: %s' ), $job['set'] ) : sprintf( n4s_t( 'Wiederherstellung fehlgeschlagen: %s', 'Restore failed: %s' ), isset( $job['error'] ) ? $job['error'] : '' );
		n4s_bk_restore_options_back( $job );
	}
	foreach ( glob( n4s_bk_dir() . '/*.lst' ) ?: array() as $f ) {
		wp_delete_file( $f );
	}
	foreach ( glob( n4s_bk_dir() . '/*.tmp' ) ?: array() as $f ) {
		wp_delete_file( $f );
	}
	n4s_bk_maint_stop( $job );
	if ( isset( $job['opts']['pass'] ) ) {
		$job['opts']['pass'] = '';
	}
	$tr = isset( $job['trigger'] ) ? $job['trigger'] : '';
	n4s_apps_activity( $txt, in_array( $tr, array( 'schedule', 'preupdate' ), true ) ? n4s_t( 'Zeitplan', 'Schedule' ) : ( 'ki' === $tr ? 'KI' : null ) );
}

/* ------------------------------------------------------------------ Verbindung zum Wartungsmodus */

function n4s_bk_maint_ok() {
	return function_exists( 'n4s_maint_state' ) && function_exists( 'n4s_maint_set_active' ) && function_exists( 'n4s_feature_on' ) && n4s_feature_on( 'maintenance' );
}

/** Wartungsmodus (Anlass „Update läuft“) für die Dauer eines Auftrags einschalten, wenn so eingestellt und nicht schon an. */
function n4s_bk_maint_start( &$job ) {
	if ( ! n4s_bk_maint_ok() ) {
		return;
	}
	$o  = n4s_bk_opt();
	$tr = isset( $job['trigger'] ) ? $job['trigger'] : '';
	$want = 'restore' === $job['type'] ? ! empty( $o['maint_restore'] ) : ( ! empty( $o['maint_backup'] ) && in_array( $tr, array( 'manual', 'schedule', 'ki' ), true ) );
	if ( ! $want ) {
		return;
	}
	$st = n4s_maint_state();
	if ( ! empty( $st['active'] ) ) {
		return;
	}
	$m           = n4s_maint_opt( true );
	$prev        = $m['mode'];
	$m['mode']   = 'update';
	n4s_maint_save( $m );
	n4s_maint_set_active( true, 'Backup' );
	$job['maint'] = array( 'mode' => $prev );
	n4s_bk_log( $job, n4s_t( 'Wartungsmodus für die Dauer des Auftrags eingeschaltet', 'Maintenance mode switched on for the duration of the job' ) );
}

/** Wartungsmodus wieder ausschalten, wenn ihn dieser Auftrag eingeschaltet hat. */
function n4s_bk_maint_stop( &$job ) {
	if ( empty( $job['maint'] ) || ! n4s_bk_maint_ok() ) {
		return;
	}
	n4s_maint_set_active( false, 'Backup' );
	$m         = n4s_maint_opt( true );
	$m['mode'] = $job['maint']['mode'];
	n4s_maint_save( $m );
	$job['maint'] = null;
	n4s_bk_log( $job, n4s_t( 'Wartungsmodus wieder ausgeschaltet', 'Maintenance mode switched off again' ) );
}

/** Beginnt der Wartungsmodus (von Hand oder nach Zeitplan), zuerst die Datenbank sichern, wenn so eingestellt. */
add_action(
	'n4s_maint_event',
	function ( $event, $by ) {
		$o = n4s_bk_opt();
		if ( 'start' !== $event || empty( $o['maint_pre'] ) || 'Backup' === $by || n4s_bk_running() ) {
			return;
		}
		$r = n4s_bk_start_backup( array( 'db' ), 'premaint', array( 'label' => n4s_t( 'vor Wartung', 'before maintenance' ) ) );
		if ( ! is_wp_error( $r ) ) {
			spawn_cron();
		}
	},
	10,
	2
);

/* ------------------------------------------------------------------ Phasen der Sicherung */

/** Datenbank in Teile zu je 8 MB (gzip) schreiben. */
function n4s_bk_ph_db( &$job, $end ) {
	global $wpdb;
	$o   = n4s_bk_opt();
	$ctx = &$job['ctx'];
	if ( ! isset( $ctx['tables'] ) ) {
		$tables = array();
		foreach ( (array) $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N ) as $r ) {
			if ( isset( $r[1] ) && 'BASE TABLE' !== $r[1] ) {
				continue;
			}
			if ( $o['all_tables'] || ! empty( $job['full'] ) || 0 === strpos( $r[0], $wpdb->prefix ) ) {
				$tables[] = $r[0];
			}
		}
		$ctx['tables'] = $tables;
		$ctx['ti']     = 0;
		$ctx['off']    = 0;
		$ctx['chunk']  = 1;
		$ctx['bytes']  = 0;
		$ctx['rows']   = 0;
		n4s_bk_log( $job, sprintf( n4s_t( '%d Tabellen', '%d tables' ), count( $tables ) ) );
	}
	$dir  = n4s_bk_dir();
	$open = function () use ( &$ctx, $dir, $job ) {
		return gzopen( $dir . '/' . $job['id'] . '-db' . $ctx['chunk'] . '.sql.gz', 'ab6' );
	};
	$gz = $open();
	if ( ! $gz ) {
		return new WP_Error( 'n4s_bk_w', n4s_t( 'Die Datenbank-Datei kann nicht geschrieben werden.', 'The database file cannot be written.' ) );
	}
	$write = function ( $sql ) use ( &$gz, &$ctx, $open ) {
		gzwrite( $gz, $sql );
		$ctx['bytes'] += strlen( $sql );
		if ( $ctx['bytes'] > 8 * MB_IN_BYTES ) {
			gzclose( $gz );
			++$ctx['chunk'];
			$ctx['bytes'] = 0;
			$gz           = $open();
		}
	};
	$total = max( 1, count( $ctx['tables'] ) );
	while ( $ctx['ti'] < count( $ctx['tables'] ) ) {
		$t = $ctx['tables'][ $ctx['ti'] ];
		$q = '`' . str_replace( '`', '``', $t ) . '`';
		if ( 0 === $ctx['off'] ) {
			$c = $wpdb->get_row( 'SHOW CREATE TABLE ' . $q, ARRAY_N );
			if ( ! $c || empty( $c[1] ) ) {
				n4s_bk_log( $job, $t . ': ' . n4s_t( 'Struktur nicht lesbar, übersprungen', 'structure not readable, skipped' ), 'warn' );
				++$ctx['ti'];
				continue;
			}
			$write( 'DROP TABLE IF EXISTS ' . $q . ";\n" . str_replace( array( "\r\n", "\n" ), ' ', $c[1] ) . ";\n" );
		}
		$cols = $wpdb->get_results( 'SHOW COLUMNS FROM ' . $q, ARRAY_A );
		$kind = array();
		$pk   = array();
		foreach ( (array) $cols as $col ) {
			$ty = strtolower( $col['Type'] );
			if ( preg_match( '/(blob|binary|bit)/', $ty ) ) {
				$kind[] = 'hex';
			} elseif ( preg_match( '/^(tiny|small|medium|big)?int|^decimal|^float|^double|^year/', $ty ) ) {
				$kind[] = 'num';
			} else {
				$kind[] = 'str';
			}
			if ( 'PRI' === $col['Key'] ) {
				$pk[] = '`' . str_replace( '`', '``', $col['Field'] ) . '`';
			}
		}
		$order = $pk ? ' ORDER BY ' . implode( ',', $pk ) : '';
		while ( true ) {
			$rows = $wpdb->get_results( 'SELECT * FROM ' . $q . $order . ' LIMIT ' . (int) $ctx['off'] . ',300', ARRAY_N );
			if ( ! $rows ) {
				break;
			}
			$vals = array();
			$len  = 0;
			foreach ( $rows as $r ) {
				$cells = array();
				foreach ( $r as $i => $v ) {
					if ( null === $v ) {
						$cells[] = 'NULL';
					} elseif ( 'hex' === $kind[ $i ] ) {
						$cells[] = '' === $v ? "''" : '0x' . bin2hex( $v );
					} elseif ( 'num' === $kind[ $i ] && is_numeric( $v ) ) {
						$cells[] = $v;
					} else {
						$cells[] = "'" . $wpdb->_real_escape( $v ) . "'";
					}
				}
				$row    = '(' . implode( ',', $cells ) . ')';
				$vals[] = $row;
				$len   += strlen( $row );
				if ( $len > 400000 ) {
					$write( 'INSERT INTO ' . $q . ' VALUES ' . implode( ',', $vals ) . ";\n" );
					$vals = array();
					$len  = 0;
				}
			}
			if ( $vals ) {
				$write( 'INSERT INTO ' . $q . ' VALUES ' . implode( ',', $vals ) . ";\n" );
			}
			$ctx['off']  += count( $rows );
			$ctx['rows'] += count( $rows );
			if ( microtime( true ) > $end ) {
				gzclose( $gz );
				$ctx['frac'] = $ctx['ti'] / $total;
				return false;
			}
		}
		++$ctx['ti'];
		$ctx['off'] = 0;
		if ( microtime( true ) > $end ) {
			gzclose( $gz );
			$ctx['frac'] = $ctx['ti'] / $total;
			return false;
		}
	}
	gzclose( $gz );
	n4s_bk_log( $job, sprintf( n4s_t( 'Datenbank: %1$d Tabellen, %2$d Zeilen, %3$d Teil(e)', 'Database: %1$d tables, %2$d rows, %3$d part(s)' ), count( $ctx['tables'] ), $ctx['rows'], $ctx['chunk'] ) );
	foreach ( glob( $dir . '/' . $job['id'] . '-db*.sql.gz' ) ?: array() as $f ) {
		$job['files'][] = basename( $f );
	}
	return true;
}

/* ---------- Verschlüsselung (AES-256-GCM in Blöcken) ---------- */

function n4s_bk_enc_key( $pass, $salt ) {
	return hash_pbkdf2( 'sha256', $pass, $salt, 100000, 32, true );
}

/** Datei verschlüsseln: Kopf „N4SENC1\0“ + Salt, danach Blöcke (Länge, IV, Tag, Daten). */
function n4s_bk_encrypt_file( $in, $out, $pass ) {
	if ( ! function_exists( 'openssl_encrypt' ) ) {
		return false;
	}
	$salt = random_bytes( 16 );
	$key  = n4s_bk_enc_key( $pass, $salt );
	$src  = fopen( $in, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	$dst  = fopen( $out, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	if ( ! $src || ! $dst ) {
		return false;
	}
	fwrite( $dst, "N4SENC1\0" . $salt );
	while ( ! feof( $src ) ) {
		$chunk = fread( $src, 1048576 );
		if ( false === $chunk || '' === $chunk ) {
			break;
		}
		$iv  = random_bytes( 12 );
		$tag = '';
		$ct  = openssl_encrypt( $chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
		if ( false === $ct ) {
			return false;
		}
		fwrite( $dst, pack( 'N', strlen( $ct ) ) . $iv . $tag . $ct );
	}
	fclose( $src ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	fclose( $dst ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	return true;
}

/** Entschlüsseln: true, 'pass' (falsches Passwort) oder false (Datei beschädigt). */
function n4s_bk_decrypt_file( $in, $out, $pass ) {
	$src = fopen( $in, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	if ( ! $src || "N4SENC1\0" !== fread( $src, 8 ) ) {
		return false;
	}
	$salt = fread( $src, 16 );
	$key  = n4s_bk_enc_key( $pass, $salt );
	$dst  = fopen( $out, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	while ( ! feof( $src ) ) {
		$h = fread( $src, 4 );
		if ( false === $h || 4 !== strlen( $h ) ) {
			break;
		}
		$len = unpack( 'N', $h )[1];
		$iv  = fread( $src, 12 );
		$tag = fread( $src, 16 );
		$ct  = $len > 0 ? fread( $src, $len ) : '';
		$pt  = openssl_decrypt( $ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $pt ) {
			fclose( $dst ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			wp_delete_file( $out );
			return 'pass';
		}
		fwrite( $dst, $pt );
	}
	fclose( $src ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	fclose( $dst ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	return true;
}

function n4s_bk_ph_encrypt( &$job ) {
	$o   = n4s_bk_opt();
	$dir = n4s_bk_dir();
	if ( ! function_exists( 'openssl_encrypt' ) || ! in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
		return new WP_Error( 'n4s_bk_enc', n4s_t( 'Verschlüsseln nicht möglich (OpenSSL fehlt). Bitte das Passwort in den Einstellungen leeren.', 'Encryption is not possible (OpenSSL missing). Please clear the passphrase in the settings.' ) );
	}
	$new = array();
	foreach ( $job['files'] as $f ) {
		if ( preg_match( '/-db\d+\.sql\.gz$/', $f ) ) {
			if ( ! n4s_bk_encrypt_file( $dir . '/' . $f, $dir . '/' . $f . '.n4s', (string) $o['encrypt'] ) ) {
				return new WP_Error( 'n4s_bk_enc', n4s_t( 'Verschlüsseln fehlgeschlagen.', 'Encryption failed.' ) );
			}
			wp_delete_file( $dir . '/' . $f );
			$f = $f . '.n4s';
		}
		$new[] = $f;
	}
	$job['files']      = $new;
	$job['encrypted']  = 1;
	n4s_bk_log( $job, n4s_t( 'Datenbank verschlüsselt (AES-256)', 'Database encrypted (AES-256)' ) );
	return true;
}

/* ---------- Dateien ---------- */

/** Dateiliste eines Bestandteils in <id>-<teil>.lst schreiben (relative Pfade zum Wurzelordner). */
function n4s_bk_ph_list( &$job, $end, $part ) {
	$roots = n4s_bk_roots();
	$root  = $roots[ $part ];
	$o     = n4s_bk_opt();
	$pat   = array_filter( array_map( 'trim', preg_split( '/\R/', (string) $o['exclude'] ) ) );
	$lst   = n4s_bk_dir() . '/' . $job['id'] . '-' . $part . '.lst';
	$fh    = fopen( $lst, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	if ( ! $fh ) {
		return new WP_Error( 'n4s_bk_w', n4s_t( 'Die Dateiliste kann nicht geschrieben werden.', 'The file list cannot be written.' ) );
	}
	$n    = 0;
	$size = 0;
	$skip = array();
	if ( 'others' === $part ) {
		$skip = array( $roots['plugins'], $roots['themes'], $roots['uploads'], rtrim( n4s_bk_dir( false ), '/\\' ) );
	}
	$add = function ( $abs, $rel ) use ( $fh, &$n, &$size, $pat ) {
		if ( n4s_bk_excluded( $rel, $pat ) || ! is_file( $abs ) || is_link( $abs ) || ! is_readable( $abs ) ) {
			return;
		}
		fwrite( $fh, $rel . "\n" );
		++$n;
		$size += (int) filesize( $abs );
	};
	if ( 'core' === $part ) {
		foreach ( array( 'wp-config.php', '.htaccess', 'robots.txt', 'php.ini', '.user.ini' ) as $f ) {
			if ( is_file( $root . '/' . $f ) ) {
				$add( $root . '/' . $f, $f );
			}
		}
		if ( ! is_file( $root . '/wp-config.php' ) && is_file( dirname( $root ) . '/wp-config.php' ) ) {
			$add( dirname( $root ) . '/wp-config.php', '../wp-config.php' ); // wird nur gelistet, beim Packen als wp-config.php abgelegt.
		}
	} else {
		$only = isset( $job['only'][ $part ] ) ? (array) $job['only'][ $part ] : array();
		$bases = $only ? $only : array( '' );
		foreach ( $bases as $b ) {
			$b    = trim( (string) $b, '/' );
			$base = '' === $b ? $root : $root . '/' . $b;
			if ( is_file( $base ) ) {
				$add( $base, $b );
				continue;
			}
			if ( ! is_dir( $base ) ) {
				continue;
			}
			$it = new RecursiveIteratorIterator(
				new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ),
					function ( $cur ) use ( $skip, $pat, $root ) {
						$p = str_replace( '\\', '/', $cur->getPathname() );
						if ( $cur->isLink() || in_array( rtrim( $p, '/' ), $skip, true ) ) {
							return false;
						}
						return ! ( $cur->isDir() && n4s_bk_excluded( ltrim( substr( $p, strlen( $root ) ), '/' ), $pat ) );
					}
				),
				RecursiveIteratorIterator::LEAVES_ONLY,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);
			foreach ( $it as $f ) {
				$p = str_replace( '\\', '/', $f->getPathname() );
				$add( $p, ltrim( substr( $p, strlen( $root ) ), '/' ) );
			}
		}
	}
	fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	$job['lists'][ $part ] = array( 'n' => $n, 'size' => $size );
	n4s_bk_log( $job, sprintf( n4s_t( '%1$s: %2$d Dateien (%3$s)', '%1$s: %2$d files (%3$s)' ), n4s_bk_part_names()[ $part ], $n, n4s_bk_size( $size ) ) );
	return true;
}

/** Dateien in ZIP-Teile packen (Teile ab „split_mb“ MB beginnen eine neue Datei). */
function n4s_bk_ph_zip( &$job, $end, $part ) {
	if ( ! class_exists( 'ZipArchive' ) ) {
		return new WP_Error( 'n4s_bk_zip', n4s_t( 'Die PHP-Erweiterung „zip“ fehlt.', 'The PHP extension "zip" is missing.' ) );
	}
	$o     = n4s_bk_opt();
	$roots = n4s_bk_roots();
	$root  = $roots[ $part ];
	$dir   = n4s_bk_dir();
	$lst   = $dir . '/' . $job['id'] . '-' . $part . '.lst';
	$ctx   = &$job['ctx'];
	if ( ! isset( $ctx['off'] ) ) {
		$ctx = array( 'off' => 0, 'zip' => 1, 'cnt' => 0 );
	}
	$total = max( 1, (int) $job['lists'][ $part ]['n'] );
	$split = max( 20, (int) $o['split_mb'] ) * MB_IN_BYTES;
	if ( 0 === (int) $job['lists'][ $part ]['n'] || ! is_file( $lst ) ) {
		return true;
	}
	$fh = fopen( $lst, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	fseek( $fh, (int) $ctx['off'] );
	$store = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'zip', 'gz', 'mp3', 'mp4', 'mov', 'webm', 'pdf', 'woff2', '7z', 'rar' );
	while ( ! feof( $fh ) ) {
		$name = $ctx['zip'] > 1 ? $part . $ctx['zip'] : $part;
		$path = $dir . '/' . $job['id'] . '-' . $name . '.zip';
		if ( is_file( $path ) && filesize( $path ) > $split ) {
			++$ctx['zip'];
			continue;
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::CREATE ) ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new WP_Error( 'n4s_bk_zip', n4s_t( 'Die ZIP-Datei kann nicht geschrieben werden.', 'The ZIP file cannot be written.' ) );
		}
		$bytes = 0;
		$cnt   = 0;
		while ( ( $line = fgets( $fh ) ) !== false ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
			$ctx['off'] = ftell( $fh );
			$rel        = rtrim( $line, "\r\n" );
			$abs        = ( 0 === strpos( $rel, '../' ) ) ? dirname( $root ) . '/' . substr( $rel, 3 ) : $root . '/' . $rel;
			$local      = ( 0 === strpos( $rel, '../' ) ) ? substr( $rel, 3 ) : $rel;
			if ( '' === $rel || ! is_file( $abs ) || ! is_readable( $abs ) ) {
				continue;
			}
			$zip->addFile( $abs, $local );
			if ( in_array( strtolower( pathinfo( $local, PATHINFO_EXTENSION ) ), $store, true ) ) {
				$zip->setCompressionName( $local, ZipArchive::CM_STORE );
			}
			$bytes += (int) filesize( $abs );
			++$cnt;
			++$ctx['cnt'];
			if ( $bytes > 40 * MB_IN_BYTES || $cnt >= 400 ) {
				break;
			}
		}
		if ( $cnt > 0 && true !== $zip->close() ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new WP_Error( 'n4s_bk_zip', n4s_t( 'Die ZIP-Datei konnte nicht abgeschlossen werden (Speicherplatz?).', 'The ZIP file could not be finished (disk space?).' ) );
		}
		if ( 0 === $cnt ) {
			@$zip->close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$ctx['frac'] = min( 1, $ctx['cnt'] / $total );
		if ( microtime( true ) > $end && ! feof( $fh ) ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
	}
	fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	foreach ( glob( $dir . '/' . $job['id'] . '-' . $part . '*.zip' ) ?: array() as $f ) {
		$job['files'][] = basename( $f );
	}
	return true;
}

/** Prüfsummen und Verzeichnis (manifest.json) der Sicherung. */
function n4s_bk_ph_sums( &$job ) {
	$dir   = n4s_bk_dir();
	$parts = array();
	$job['files'] = array_values( array_unique( $job['files'] ) );
	foreach ( $job['files'] as $f ) {
		if ( ! is_file( $dir . '/' . $f ) ) {
			continue;
		}
		$kind = 'db';
		if ( preg_match( '/-(plugins|themes|uploads|others|core)\d*\.zip$/', $f, $m ) ) {
			$kind = $m[1];
		}
		$parts[ $f ] = array( 'part' => $kind, 'size' => filesize( $dir . '/' . $f ), 'sha256' => hash_file( 'sha256', $dir . '/' . $f ) );
	}
	if ( ! $parts ) {
		return new WP_Error( 'n4s_bk_empty', n4s_t( 'Die Sicherung enthält keine Dateien.', 'The backup contains no files.' ) );
	}
	global $wp_version, $wpdb;
	$man = array(
		'format'    => 1,
		'id'        => $job['id'],
		'time'      => $job['started'],
		'trigger'   => $job['trigger'],
		'label'     => $job['label'],
		'full'      => ! empty( $job['full'] ) ? 1 : 0,
		'site'      => site_url(),
		'home'      => home_url(),
		'prefix'    => $wpdb->prefix,
		'wp'        => $wp_version,
		'n4s'       => N4S_APPS_VERSION,
		'encrypted' => ! empty( $job['encrypted'] ) ? 1 : 0,
		'parts'     => $parts,
	);
	file_put_contents( $dir . '/' . $job['id'] . '-manifest.json', wp_json_encode( $man, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$job['manifest'] = $man;
	$sets            = n4s_bk_sets();
	$sets[ $job['id'] ] = array_merge( $man, array( 'local' => true, 'remote' => array() ) );
	update_option( 'n4s_backup_sets', $sets, false );
	n4s_bk_log( $job, sprintf( n4s_t( '%1$d Datei(en), %2$s', '%1$d file(s), %2$s' ), count( $parts ), n4s_bk_size( array_sum( wp_list_pluck( $parts, 'size' ) ) ) ) );
	return true;
}

/* ------------------------------------------------------------------ Verzeichnis der Sicherungen */

function n4s_bk_sets() {
	$s = get_option( 'n4s_backup_sets', array() );
	$s = is_array( $s ) ? $s : array();
	uasort(
		$s,
		function ( $a, $b ) {
			return (int) $b['time'] - (int) $a['time'];
		}
	);
	return $s;
}

function n4s_bk_set_save( $set ) {
	$s = get_option( 'n4s_backup_sets', array() );
	$s = is_array( $s ) ? $s : array();
	$s[ $set['id'] ] = $set;
	update_option( 'n4s_backup_sets', $s, false );
}

/** Ordner neu einlesen: Sicherungen anhand der manifest.json aufnehmen (z. B. per FTP kopiert), fehlende lokal markieren. */
function n4s_bk_rescan() {
	$dir  = n4s_bk_dir();
	$sets = n4s_bk_sets();
	$n    = 0;
	foreach ( glob( $dir . '/*-manifest.json' ) ?: array() as $mf ) {
		$m = json_decode( (string) file_get_contents( $mf ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $m ) || empty( $m['id'] ) || ! preg_match( '/^\d{8}-\d{6}-[a-f0-9]{4}$/', $m['id'] ) || empty( $m['parts'] ) ) {
			continue;
		}
		if ( ! isset( $sets[ $m['id'] ] ) ) {
			$sets[ $m['id'] ] = array_merge( $m, array( 'local' => true, 'remote' => array() ) );
			++$n;
		}
	}
	foreach ( $sets as $id => $s ) {
		$have = true;
		foreach ( array_keys( $s['parts'] ) as $f ) {
			if ( ! is_file( $dir . '/' . $f ) ) {
				$have = false;
			}
		}
		if ( ! $have && empty( $s['remote'] ) ) {
			unset( $sets[ $id ] );
			continue;
		}
		$sets[ $id ]['local'] = $have;
	}
	update_option( 'n4s_backup_sets', $sets, false );
	return $n;
}

/** Sicherung löschen: lokale Dateien und, wenn $remote, auch die auf den Speicherzielen. */
function n4s_bk_delete_set( $id, $remote = true ) {
	$sets = get_option( 'n4s_backup_sets', array() );
	if ( ! isset( $sets[ $id ] ) ) {
		return false;
	}
	$dir = n4s_bk_dir();
	$s   = $sets[ $id ];
	foreach ( array_keys( $s['parts'] ) as $f ) {
		wp_delete_file( $dir . '/' . basename( $f ) );
	}
	wp_delete_file( $dir . '/' . $id . '-manifest.json' );
	if ( $remote && ! empty( $s['remote'] ) ) {
		$o = n4s_bk_opt();
		foreach ( $o['targets'] as $t ) {
			if ( isset( $s['remote'][ $t['id'] ] ) ) {
				foreach ( array_keys( $s['parts'] ) as $f ) {
					n4s_bk_t_del( $t, basename( $f ) );
				}
				n4s_bk_t_del( $t, $id . '-manifest.json' );
			}
		}
	}
	unset( $sets[ $id ] );
	update_option( 'n4s_backup_sets', $sets, false );
	return true;
}

/** Aufbewahrung: Anzahl getrennt für Sicherungen mit Dateien und reine Datenbank-Sicherungen, optional nach Alter. */
function n4s_bk_ph_retain( &$job ) {
	$o     = n4s_bk_opt();
	$buckets = array( 'files' => array(), 'db' => array(), 'special' => array(), 'full' => array() );
	foreach ( n4s_bk_sets() as $id => $s ) {
		$tr = isset( $s['trigger'] ) ? $s['trigger'] : '';
		if ( in_array( $tr, array( 'preupdate', 'prerestore' ), true ) ) {
			$buckets['special'][] = $id;
		} elseif ( ! empty( $s['full'] ) ) {
			$buckets['full'][] = $id;
		} else {
			$hasfiles = false;
			foreach ( $s['parts'] as $p ) {
				if ( 'db' !== $p['part'] ) {
					$hasfiles = true;
				}
			}
			$buckets[ $hasfiles ? 'files' : 'db' ][] = $id;
		}
	}
	$keep   = array( 'files' => max( 1, (int) $o['files_keep'] ), 'db' => max( 1, (int) $o['db_keep'] ), 'special' => 3, 'full' => max( 1, (int) $o['full_keep'] ) );
	$gone   = 0;
	$sets   = n4s_bk_sets();
	foreach ( $buckets as $b => $ids ) {
		foreach ( array_slice( $ids, $keep[ $b ] ) as $id ) {
			n4s_bk_delete_set( $id, true );
			++$gone;
		}
		if ( (int) $o['keep_days'] > 0 ) {
			foreach ( array_slice( $ids, 1, $keep[ $b ] - 1 ) as $id ) { // der neueste bleibt immer
				if ( isset( $sets[ $id ] ) && (int) $sets[ $id ]['time'] < time() - (int) $o['keep_days'] * DAY_IN_SECONDS && n4s_bk_delete_set( $id, true ) ) {
					++$gone;
				}
			}
		}
	}
	if ( $gone ) {
		n4s_bk_log( $job, sprintf( n4s_t( '%d alte Sicherung(en) gelöscht', '%d old backup(s) deleted' ), $gone ) );
	}
	return true;
}

/* ------------------------------------------------------------------ Speicherziele */

function n4s_bk_target_types() {
	return array(
		'local'  => n4s_t( 'Lokaler Ordner auf dem Server (z. B. anderes Laufwerk)', 'Local folder on the server (e.g. another drive)' ),
		'ftp'    => 'FTP / FTPS',
		'webdav' => 'WebDAV (z. B. Nextcloud)',
		's3'     => n4s_t( 'S3-kompatibel (AWS, Backblaze B2, Wasabi, MinIO …)', 'S3-compatible (AWS, Backblaze B2, Wasabi, MinIO …)' ),
		'mail'   => n4s_t( 'E-Mail (nur kleine Dateien)', 'E-mail (small files only)' ),
	);
}

function n4s_bk_ph_upload( &$job, $end ) {
	$o   = n4s_bk_opt();
	$dir = n4s_bk_dir();
	$ctx = &$job['ctx'];
	$all = array_merge( array_keys( $job['manifest']['parts'] ), array( $job['id'] . '-manifest.json' ) );
	if ( ! isset( $ctx['i'] ) ) {
		$ctx['i']  = 0;
		$ctx['ok'] = array();
	}
	$jobs = array();
	foreach ( $o['targets'] as $t ) {
		foreach ( $all as $f ) {
			$jobs[] = array( $t, $f );
		}
	}
	$sets = n4s_bk_sets();
	while ( $ctx['i'] < count( $jobs ) ) {
		list( $t, $f ) = $jobs[ $ctx['i'] ];
		$r = n4s_bk_t_put( $t, $dir . '/' . $f, $f );
		if ( true === $r ) {
			$ctx['ok'][ $t['id'] ][ $f ] = true;
		} else {
			n4s_bk_log( $job, ( isset( $t['label'] ) ? $t['label'] : $t['type'] ) . ': ' . $f . ' – ' . $r, 'warn' );
		}
		++$ctx['i'];
		$ctx['frac'] = $ctx['i'] / max( 1, count( $jobs ) );
		if ( microtime( true ) > $end ) {
			return false;
		}
	}
	$okt = 0;
	foreach ( $o['targets'] as $t ) {
		if ( isset( $ctx['ok'][ $t['id'] ] ) && count( $ctx['ok'][ $t['id'] ] ) === count( $all ) ) {
			++$okt;
			$sets[ $job['id'] ]['remote'][ $t['id'] ] = true;
			n4s_bk_log( $job, sprintf( n4s_t( 'Übertragen: %s', 'Sent: %s' ), isset( $t['label'] ) && '' !== $t['label'] ? $t['label'] : $t['type'] ) );
		}
	}
	if ( isset( $sets[ $job['id'] ] ) ) {
		if ( ! $o['keep_local'] && $okt > 0 && 0 === count( array_filter( $o['targets'], function ( $t ) { return 'mail' === $t['type']; } ) ) ) {
			foreach ( array_keys( $job['manifest']['parts'] ) as $f ) {
				wp_delete_file( $dir . '/' . $f );
			}
			$sets[ $job['id'] ]['local'] = false;
		}
		update_option( 'n4s_backup_sets', $sets, false );
	}
	return true;
}

/** Datei auf ein Ziel übertragen: true oder Fehlertext. */
function n4s_bk_t_put( $t, $path, $name ) {
	switch ( $t['type'] ) {
		case 'local':
			$d = n4s_bk_local_dir( $t );
			if ( ! is_string( $d ) || '' === $d || '/' !== substr( $d, -1 ) ) {
				return n4s_t( 'Ordner nicht nutzbar: ', 'Folder not usable: ' ) . ( is_string( $d ) ? $d : '' );
			}
			return @copy( $path, $d . $name ) ? true : n4s_t( 'Kopieren fehlgeschlagen (Platz oder Rechte?)', 'Copy failed (space or permissions?)' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		case 'ftp':
			$c = n4s_bk_ftp_open( $t );
			if ( ! is_resource( $c ) && ! is_object( $c ) ) {
				return (string) $c;
			}
			$ok = @ftp_put( $c, $name, $path, FTP_BINARY ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			ftp_close( $c );
			return $ok ? true : n4s_t( 'FTP-Übertragung fehlgeschlagen', 'FTP transfer failed' );
		case 'webdav':
			$r = n4s_bk_curl( 'PUT', n4s_bk_dav_url( $t, $name ), array( 'userpwd' => $t['user'] . ':' . $t['pass'], 'infile' => $path ) );
			return ( $r['code'] >= 200 && $r['code'] < 300 ) ? true : n4s_bk_http_err( $r );
		case 's3':
			$r = n4s_bk_s3_request( $t, 'PUT', $name, array( 'infile' => $path ) );
			return ( $r['code'] >= 200 && $r['code'] < 300 ) ? true : n4s_bk_http_err( $r );
		case 'mail':
			if ( filesize( $path ) > 10 * MB_IN_BYTES ) {
				return n4s_t( 'Datei größer als 10 MB, per E-Mail übersprungen', 'File larger than 10 MB, skipped for e-mail' );
			}
			$to = $t['to'] ? $t['to'] : get_option( 'admin_email' );
			return wp_mail( $to, '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] Backup ' . $name, n4s_t( 'Sicherungsdatei im Anhang.', 'Backup file attached.' ), '', array( $path ) ) ? true : n4s_t( 'E-Mail nicht gesendet', 'E-mail not sent' );
	}
	return 'unknown target';
}

/** Datei von einem Ziel holen: true oder Fehlertext. */
function n4s_bk_t_get( $t, $name, $dest ) {
	switch ( $t['type'] ) {
		case 'local':
			$d = n4s_bk_local_dir( $t );
			if ( ! is_string( $d ) || '/' !== substr( $d, -1 ) || ! is_file( $d . $name ) ) {
				return n4s_t( 'Datei nicht im Ordner gefunden', 'File not found in the folder' );
			}
			return @copy( $d . $name, $dest ) ? true : n4s_t( 'Kopieren fehlgeschlagen', 'Copy failed' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		case 'ftp':
			$c = n4s_bk_ftp_open( $t );
			if ( ! is_resource( $c ) && ! is_object( $c ) ) {
				return (string) $c;
			}
			$ok = @ftp_get( $c, $dest, $name, FTP_BINARY ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			ftp_close( $c );
			return $ok ? true : n4s_t( 'FTP-Abruf fehlgeschlagen', 'FTP download failed' );
		case 'webdav':
			$r = n4s_bk_curl( 'GET', n4s_bk_dav_url( $t, $name ), array( 'userpwd' => $t['user'] . ':' . $t['pass'], 'outfile' => $dest ) );
			return ( 200 === $r['code'] ) ? true : n4s_bk_http_err( $r );
		case 's3':
			$r = n4s_bk_s3_request( $t, 'GET', $name, array( 'outfile' => $dest ) );
			return ( 200 === $r['code'] ) ? true : n4s_bk_http_err( $r );
	}
	return n4s_t( 'Dieses Ziel kann nicht gelesen werden.', 'This target cannot be read.' );
}

function n4s_bk_t_del( $t, $name ) {
	switch ( $t['type'] ) {
		case 'local':
			$d = n4s_bk_local_dir( $t, false );
			if ( is_string( $d ) && '/' === substr( $d, -1 ) && is_file( $d . $name ) ) {
				wp_delete_file( $d . $name );
			}
			return true;
		case 'ftp':
			$c = n4s_bk_ftp_open( $t );
			if ( is_resource( $c ) || is_object( $c ) ) {
				@ftp_delete( $c, $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				ftp_close( $c );
			}
			return true;
		case 'webdav':
			n4s_bk_curl( 'DELETE', n4s_bk_dav_url( $t, $name ), array( 'userpwd' => $t['user'] . ':' . $t['pass'] ) );
			return true;
		case 's3':
			n4s_bk_s3_request( $t, 'DELETE', $name, array() );
			return true;
	}
	return true;
}

/** Verbindung prüfen: kleine Datei senden und löschen. */
function n4s_bk_t_test( $t ) {
	if ( 'mail' === $t['type'] ) {
		return true;
	}
	if ( 'local' === $t['type'] ) {
		$d = n4s_bk_local_dir( $t );
		if ( ! is_string( $d ) || '/' !== substr( $d, -1 ) ) {
			return (string) $d;
		}
	}
	$tmp = n4s_bk_dir() . '/test-' . bin2hex( random_bytes( 3 ) ) . '.tmp';
	file_put_contents( $tmp, 'n4s backup test' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$r = n4s_bk_t_put( $t, $tmp, 'n4s-test.txt' );
	wp_delete_file( $tmp );
	if ( true === $r ) {
		n4s_bk_t_del( $t, 'n4s-test.txt' );
	}
	return $r;
}

/** Lokaler Zielordner mit abschließendem „/“ (wird angelegt und geschützt) oder Fehlertext. */
function n4s_bk_local_dir( $t, $create = true ) {
	$d = str_replace( '\\', '/', trim( (string) $t['dir'] ) );
	if ( '' === $d || ( '/' !== $d[0] && ! preg_match( '#^[A-Za-z]:/#', $d ) ) ) {
		return n4s_t( 'Bitte einen absoluten Pfad angeben (z. B. /var/backups/seite).', 'Please give an absolute path (e.g. /var/backups/site).' );
	}
	if ( false !== strpos( $d, '..' ) || false !== strpos( $d, "\0" ) ) {
		return n4s_t( 'Der Pfad darf kein „..“ enthalten.', 'The path must not contain "..".' );
	}
	$d = rtrim( $d, '/' ) . '/';
	$own = rtrim( str_replace( '\\', '/', n4s_bk_dir( false ) ), '/' ) . '/';
	if ( $d === $own ) {
		return n4s_t( 'Das ist der Sicherungsordner dieser Seite selbst.', 'That is this site\'s own backup folder.' );
	}
	if ( $create && ! is_dir( $d ) && ! wp_mkdir_p( $d ) ) {
		return n4s_t( 'Der Ordner kann nicht angelegt werden.', 'The folder cannot be created.' );
	}
	if ( $create && ! wp_is_writable( $d ) ) {
		return n4s_t( 'Der Ordner ist nicht beschreibbar.', 'The folder is not writable.' );
	}
	// Liegt der Ordner im Web-Verzeichnis, gegen Abruf sperren.
	$web = rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';
	if ( $create && 0 === strpos( $d, $web ) ) {
		foreach ( array( 'index.php' => "<?php\n// Silence is golden.\n", '.htaccess' => "Require all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n" ) as $f => $c ) {
			if ( ! file_exists( $d . $f ) ) {
				file_put_contents( $d . $f, $c ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}
	return $d;
}

function n4s_bk_http_err( $r ) {
	if ( ! empty( $r['err'] ) ) {
		return $r['err'];
	}
	return 'HTTP ' . $r['code'] . ( ! empty( $r['body'] ) ? ': ' . mb_substr( wp_strip_all_tags( $r['body'] ), 0, 160 ) : '' );
}

function n4s_bk_ftp_open( $t ) {
	if ( ! function_exists( 'ftp_connect' ) ) {
		return n4s_t( 'Die PHP-Erweiterung „ftp“ fehlt.', 'The PHP extension "ftp" is missing.' );
	}
	$port = $t['port'] ? (int) $t['port'] : 21;
	$c    = ! empty( $t['ssl'] ) ? @ftp_ssl_connect( $t['host'], $port, 20 ) : @ftp_connect( $t['host'], $port, 20 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	if ( ! $c ) {
		return n4s_t( 'Keine Verbindung zum FTP-Server', 'Cannot connect to the FTP server' );
	}
	if ( ! @ftp_login( $c, $t['user'], $t['pass'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
		ftp_close( $c );
		return n4s_t( 'FTP-Anmeldung fehlgeschlagen', 'FTP login failed' );
	}
	ftp_pasv( $c, true );
	$d = trim( (string) $t['dir'], '/' );
	if ( '' !== $d ) {
		$path = '';
		foreach ( explode( '/', $d ) as $seg ) {
			$path .= ( '' === $path ? '' : '/' ) . $seg;
			if ( ! @ftp_chdir( $c, '/' . $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				@ftp_mkdir( $c, '/' . $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( ! @ftp_chdir( $c, '/' . $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					ftp_close( $c );
					return n4s_t( 'FTP-Ordner nicht erreichbar', 'FTP folder not reachable' );
				}
			}
		}
	}
	return $c;
}

function n4s_bk_dav_url( $t, $name ) {
	return rtrim( $t['url'], '/' ) . '/' . rawurlencode( $name );
}

/** cURL-Aufruf mit Datei-Streaming: Rückgabe code, body, err. */
function n4s_bk_curl( $method, $url, $a ) {
	if ( ! function_exists( 'curl_init' ) || ! preg_match( '#^https?://#i', $url ) ) {
		return array( 'code' => 0, 'body' => '', 'err' => n4s_t( 'cURL fehlt oder Adresse ungültig', 'cURL missing or invalid address' ) );
	}
	$ch  = curl_init( $url );
	$h   = isset( $a['headers'] ) ? $a['headers'] : array();
	$h[] = 'Expect:';
	$opt = array(
		CURLOPT_CUSTOMREQUEST  => $method,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_CONNECTTIMEOUT => 20,
		CURLOPT_TIMEOUT        => 7200,
		CURLOPT_HTTPHEADER     => $h,
		CURLOPT_FOLLOWLOCATION => false,
	);
	if ( ! empty( $a['userpwd'] ) && ':' !== $a['userpwd'] ) {
		$opt[ CURLOPT_USERPWD ] = $a['userpwd'];
	}
	$in  = null;
	$out = null;
	if ( ! empty( $a['infile'] ) ) {
		$in                       = fopen( $a['infile'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$opt[ CURLOPT_UPLOAD ]    = true;
		$opt[ CURLOPT_INFILE ]    = $in;
		$opt[ CURLOPT_INFILESIZE ] = filesize( $a['infile'] );
	}
	if ( ! empty( $a['outfile'] ) ) {
		$out                            = fopen( $a['outfile'], 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$opt[ CURLOPT_FILE ]            = $out;
		$opt[ CURLOPT_RETURNTRANSFER ]  = false;
	}
	curl_setopt_array( $ch, $opt );
	$body = curl_exec( $ch );
	$res  = array( 'code' => (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE ), 'body' => is_string( $body ) ? $body : '', 'err' => curl_error( $ch ) );
	curl_close( $ch );
	foreach ( array( $in, $out ) as $f ) {
		if ( $f ) {
			fclose( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}
	if ( 200 !== $res['code'] && $out && ! empty( $a['outfile'] ) ) {
		wp_delete_file( $a['outfile'] );
	}
	return $res;
}

/** AWS Signature Version 4: gibt den Wert des Authorization-Headers zurück. $headers: Name => Wert (klein geschrieben, ohne Authorization). */
function n4s_bk_sigv4( $method, $path, $query, $headers, $payload_hash, $region, $ak, $sk, $amzdate, $service = 's3' ) {
	ksort( $headers );
	$canon_h = '';
	foreach ( $headers as $k => $v ) {
		$canon_h .= $k . ':' . trim( $v ) . "\n";
	}
	$signed = implode( ';', array_keys( $headers ) );
	$canon  = $method . "\n" . $path . "\n" . $query . "\n" . $canon_h . "\n" . $signed . "\n" . $payload_hash;
	$day    = substr( $amzdate, 0, 8 );
	$scope  = $day . '/' . $region . '/' . $service . '/aws4_request';
	$sts    = "AWS4-HMAC-SHA256\n" . $amzdate . "\n" . $scope . "\n" . hash( 'sha256', $canon );
	$k      = hash_hmac( 'sha256', 'aws4_request', hash_hmac( 'sha256', $service, hash_hmac( 'sha256', $region, hash_hmac( 'sha256', $day, 'AWS4' . $sk, true ), true ), true ), true );
	$sig    = hash_hmac( 'sha256', $sts, $k );
	return 'AWS4-HMAC-SHA256 Credential=' . $ak . '/' . $scope . ', SignedHeaders=' . $signed . ', Signature=' . $sig;
}

function n4s_bk_s3_request( $t, $method, $name, $a ) {
	$region = $t['region'] ? $t['region'] : 'us-east-1';
	$ep     = $t['endpoint'] ? preg_replace( '#^https?://#i', '', rtrim( $t['endpoint'], '/' ) ) : 's3.' . $region . '.amazonaws.com';
	$scheme = ( $t['endpoint'] && 0 === stripos( $t['endpoint'], 'http://' ) ) ? 'http' : 'https';
	$key    = trim( (string) $t['prefix'], '/' );
	$key    = ( '' === $key ? '' : $key . '/' ) . $name;
	$enc    = implode( '/', array_map( 'rawurlencode', explode( '/', $key ) ) );
	if ( ! empty( $t['pathstyle'] ) || $t['endpoint'] ) {
		$host = $ep;
		$path = '/' . rawurlencode( $t['bucket'] ) . '/' . $enc;
	} else {
		$host = $t['bucket'] . '.' . $ep;
		$path = '/' . $enc;
	}
	$date = gmdate( 'Ymd\THis\Z' );
	$hash = 'PUT' === $method ? 'UNSIGNED-PAYLOAD' : hash( 'sha256', '' );
	if ( 'PUT' === $method && 'http' === $scheme ) {
		$hash = hash_file( 'sha256', $a['infile'] );
	}
	$hd   = array( 'host' => $host, 'x-amz-content-sha256' => $hash, 'x-amz-date' => $date );
	$auth = n4s_bk_sigv4( $method, $path, '', $hd, $hash, $region, $t['access'], $t['secret'], $date );
	$a['headers'] = array( 'x-amz-content-sha256: ' . $hash, 'x-amz-date: ' . $date, 'Authorization: ' . $auth );
	return n4s_bk_curl( $method, $scheme . '://' . $host . $path, $a );
}

/* ------------------------------------------------------------------ Bericht */

function n4s_bk_ph_report( &$job ) {
	$o = n4s_bk_opt();
	if ( in_array( $job['trigger'], array( 'preupdate', 'prerestore' ), true ) && empty( $job['warn'] ) ) {
		return true;
	}
	if ( 'never' === $o['mail_when'] || ( 'error' === $o['mail_when'] && empty( $job['warn'] ) ) ) {
		return true;
	}
	n4s_bk_mail_report( $job, true );
	return true;
}

function n4s_bk_mail_report( $job, $ok ) {
	$o  = n4s_bk_opt();
	$to = array_filter( array_map( 'trim', preg_split( '/[\s,;]+/', (string) $o['mail'] ) ), 'is_email' );
	if ( ! $to ) {
		$to = array( get_option( 'admin_email' ) );
	}
	$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$subj = '[' . $site . '] ' . ( $ok ? ( ! empty( $job['warn'] ) ? n4s_t( 'Backup mit Warnungen', 'Backup with warnings' ) : n4s_t( 'Backup erfolgreich', 'Backup successful' ) ) : n4s_t( 'Backup fehlgeschlagen', 'Backup failed' ) );
	$body = $subj . "\n\n" . n4s_t( 'Sicherung: ', 'Backup: ' ) . $job['id'] . "\n" . n4s_t( 'Dauer: ', 'Duration: ' ) . ( time() - (int) $job['started'] ) . " s\n";
	if ( ! empty( $job['manifest']['parts'] ) ) {
		$body .= "\n" . n4s_t( 'Inhalt:', 'Contents:' ) . "\n";
		foreach ( $job['manifest']['parts'] as $f => $p ) {
			$body .= ' - ' . $f . ' (' . n4s_bk_size( $p['size'] ) . ', sha256 ' . substr( $p['sha256'], 0, 12 ) . "…)\n";
		}
	}
	$body .= "\n" . n4s_t( 'Verlauf:', 'Log:' ) . "\n";
	foreach ( array_slice( $job['log'], -40 ) as $l ) {
		$body .= wp_date( 'H:i:s', $l[0] ) . ' ' . ( 'info' === $l[1] ? '' : strtoupper( $l[1] ) . ' ' ) . $l[2] . "\n";
	}
	$body .= "\n" . admin_url( 'admin.php?page=n4s-backup' ) . "\n";
	wp_mail( $to, $subj, $body );
}

/* ------------------------------------------------------------------ Wiederherstellung */

/** Optionen, die eine Wiederherstellung der Datenbank nicht überschreiben soll. */
function n4s_bk_keep_keys() {
	return array( 'n4s_backup', 'n4s_backup_dir', 'n4s_backup_sets', 'n4s_maint' );
}

/** Wiederherstellung starten. $parts: Bestandteile, $opts: sr (Adressen ersetzen), pass (Passwort). */
function n4s_bk_start_restore( $set_id, $parts, $opts ) {
	if ( n4s_bk_running() ) {
		return new WP_Error( 'n4s_bk_busy', n4s_t( 'Es läuft bereits ein Auftrag.', 'A job is already running.' ) );
	}
	$sets = n4s_bk_sets();
	if ( ! isset( $sets[ $set_id ] ) ) {
		return new WP_Error( 'n4s_bk_set', n4s_t( 'Sicherung nicht gefunden.', 'Backup not found.' ) );
	}
	$set    = $sets[ $set_id ];
	$have   = array_unique( wp_list_pluck( $set['parts'], 'part' ) );
	$parts  = array_values( array_intersect( array_keys( n4s_bk_part_names() ), array_intersect( (array) $parts, $have ) ) );
	if ( ! $parts ) {
		return new WP_Error( 'n4s_bk_none', n4s_t( 'Bitte mindestens einen Bestandteil wählen.', 'Please choose at least one part.' ) );
	}
	global $wpdb;
	// Erst die Dateien, dann die Datenbank: So fehlen Plugins und das Theme nicht, wenn die Datenbank schon auf sie verweist
	// (WordPress schaltet ein fehlendes Theme auf ein Standardtheme zurück), und ein Fehler bei der Datenbank lässt die Dateien nicht aus.
	$phases = array( 'fetch' );
	foreach ( $parts as $p ) {
		if ( 'db' !== $p ) {
			$phases[] = 'rfiles:' . $p;
		}
	}
	if ( in_array( 'db', $parts, true ) ) {
		$phases[] = 'rdb';
		if ( ! empty( $set['prefix'] ) && $set['prefix'] !== $wpdb->prefix ) {
			$phases[] = 'prefix';
		}
		if ( ! empty( $opts['sr'] ) && ( rtrim( $set['site'], '/' ) !== rtrim( site_url(), '/' ) || rtrim( $set['home'], '/' ) !== rtrim( home_url(), '/' ) ) ) {
			$phases[] = 'sr';
		}
	}
	$phases[] = 'finish';
	$job      = array(
		'type'    => 'restore',
		'id'      => gmdate( 'Ymd-His' ) . '-r',
		'set'     => $set_id,
		'state'   => 'running',
		'trigger' => 'restore',
		'started' => time(),
		'parts'   => $parts,
		'opts'    => array( 'pass' => isset( $opts['pass'] ) ? (string) $opts['pass'] : '', 'sr' => ! empty( $opts['sr'] ) ),
		'phases'  => $phases,
		'ph'      => 0,
		'ctx'     => array(),
		'log'     => array(),
		'warn'    => 0,
		'saved'   => array(),
		'setdata' => $set,
		'token'   => bin2hex( random_bytes( 16 ) ),
	);
	n4s_bk_maint_start( $job );
	// Adressen dieser Seite: Nach der Datenbank (mit den Adressen der Sicherung) gelten site_url()/home_url() nicht mehr.
	$job['cur'] = array( 'site' => site_url(), 'home' => home_url() );
	// Einstellungen dieser Seite merken (werden nach der Datenbank wieder hergestellt).
	foreach ( n4s_bk_keep_keys() as $k ) {
		$job['saved'][ $k ] = get_option( $k, null );
	}
	if ( in_array( 'sr', $phases, true ) ) { // Adressen anpassen: die Adressen dieser Seite bleiben nach der Datenbank gültig (sonst Aussperrung)
		$job['saved']['siteurl'] = get_option( 'siteurl', null );
		$job['saved']['home']    = get_option( 'home', null );
	}
	n4s_bk_log( $job, sprintf( n4s_t( 'Wiederherstellung von %s gestartet', 'Restore of %s started' ), $set_id ) );
	n4s_bk_job_put( $job );
	n4s_bk_schedule_tick( 60 );
	return $job;
}

function n4s_bk_restore_options_back( $job ) {
	if ( empty( $job['saved'] ) ) {
		return;
	}
	foreach ( $job['saved'] as $k => $v ) {
		if ( null !== $v ) {
			update_option( $k, $v, false );
		} else {
			delete_option( $k ); // gab es vorher nicht: Einstellungen der Sicherung (Zeitpläne, Wartungsmodus usw.) nicht übernehmen
		}
	}
}

/** Fehlende Dateien der Sicherung von einem Speicherziel holen. */
function n4s_bk_ph_fetch( &$job ) {
	$sets = n4s_bk_sets();
	$set  = $sets[ $job['set'] ];
	$dir  = n4s_bk_dir();
	$o    = n4s_bk_opt();
	foreach ( $set['parts'] as $f => $p ) {
		if ( ! in_array( $p['part'], $job['parts'], true ) || is_file( $dir . '/' . $f ) ) {
			continue;
		}
		$got = false;
		foreach ( $o['targets'] as $t ) {
			if ( isset( $set['remote'][ $t['id'] ] ) && true === n4s_bk_t_get( $t, $f, $dir . '/' . $f ) ) {
				$got = true;
				n4s_bk_log( $job, sprintf( n4s_t( 'Geholt: %s', 'Fetched: %s' ), $f ) );
				break;
			}
		}
		if ( ! $got ) {
			return new WP_Error( 'n4s_bk_fetch', sprintf( n4s_t( 'Datei fehlt und konnte nicht geholt werden: %s', 'File missing and could not be fetched: %s' ), $f ) );
		}
	}
	foreach ( $set['parts'] as $f => $p ) {
		if ( in_array( $p['part'], $job['parts'], true ) && ! empty( $p['sha256'] ) && hash_file( 'sha256', $dir . '/' . $f ) !== $p['sha256'] ) {
			return new WP_Error( 'n4s_bk_sum', sprintf( n4s_t( 'Prüfsumme stimmt nicht: %s. Die Datei ist beschädigt.', 'Checksum mismatch: %s. The file is damaged.' ), $f ) );
		}
	}
	n4s_bk_log( $job, n4s_t( 'Dateien vollständig, Prüfsummen stimmen', 'Files complete, checksums match' ) );
	return true;
}

/** Datenbank wiederherstellen: Teile in Reihenfolge, je Schritt zeilenweise (jede Anweisung steht in einer Zeile). */
function n4s_bk_ph_rdb( &$job, $end ) {
	global $wpdb;
	$set = $job['setdata'];
	$dir = n4s_bk_dir();
	$ctx = &$job['ctx'];
	if ( ! isset( $ctx['files'] ) ) {
		$files = array();
		foreach ( $set['parts'] as $f => $p ) {
			if ( 'db' === $p['part'] ) {
				$files[] = $f;
			}
		}
		natsort( $files );
		$ctx['files'] = array_values( $files );
		$ctx['fi']    = 0;
		$ctx['line']  = 0;
		$ctx['err']   = 0;
		$ctx['stmts'] = 0;
	}
	$wpdb->suppress_errors( true );
	$wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );
	$wpdb->query( "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'" );
	$wpdb->query( 'SET NAMES utf8mb4' );
	$cur_prefix = $wpdb->prefix;
	$old_prefix = ! empty( $set['prefix'] ) ? $set['prefix'] : $cur_prefix;
	while ( $ctx['fi'] < count( $ctx['files'] ) ) {
		$f   = $ctx['files'][ $ctx['fi'] ];
		$src = $dir . '/' . $f;
		$tmp = null;
		if ( '.n4s' === substr( $f, -4 ) ) {
			if ( '' === $job['opts']['pass'] ) {
				return new WP_Error( 'n4s_bk_pass', n4s_t( 'Die Sicherung ist verschlüsselt. Bitte das Passwort angeben.', 'The backup is encrypted. Please enter the passphrase.' ) );
			}
			$tmp = $dir . '/' . $job['id'] . '-dec.tmp';
			$r   = n4s_bk_decrypt_file( $src, $tmp, $job['opts']['pass'] );
			if ( true !== $r ) {
				return new WP_Error( 'n4s_bk_pass', 'pass' === $r ? n4s_t( 'Das Passwort ist falsch.', 'The passphrase is wrong.' ) : n4s_t( 'Die verschlüsselte Datei ist beschädigt.', 'The encrypted file is damaged.' ) );
			}
			$src = $tmp;
		}
		$gz = gzopen( $src, 'rb' );
		if ( ! $gz ) {
			return new WP_Error( 'n4s_bk_r', n4s_t( 'Datenbank-Datei nicht lesbar: ', 'Database file not readable: ' ) . $f );
		}
		$ln = 0;
		while ( ( $line = gzgets( $gz ) ) !== false ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
			if ( $ln++ < $ctx['line'] ) {
				continue;
			}
			$sql = rtrim( $line, "\r\n" );
			if ( '' === $sql ) {
				++$ctx['line'];
				continue;
			}
			if ( $old_prefix !== $cur_prefix ) {
				$sql = preg_replace( '/^(DROP TABLE IF EXISTS `|CREATE TABLE `|INSERT INTO `)' . preg_quote( $old_prefix, '/' ) . '/', '$1' . $cur_prefix, $sql, 1 );
			}
			if ( false === $wpdb->query( $sql ) ) {
				++$ctx['err'];
				if ( $ctx['err'] <= 15 ) {
					n4s_bk_log( $job, mb_substr( $wpdb->last_error, 0, 200 ), 'warn' );
				}
			}
			++$ctx['stmts'];
			++$ctx['line'];
			if ( 0 === $ctx['stmts'] % 20 && microtime( true ) > $end ) {
				gzclose( $gz );
				if ( $tmp ) {
					wp_delete_file( $tmp );
				}
				$ctx['frac'] = $ctx['fi'] / max( 1, count( $ctx['files'] ) );
				return false;
			}
		}
		gzclose( $gz );
		if ( $tmp ) {
			wp_delete_file( $tmp );
		}
		++$ctx['fi'];
		$ctx['line'] = 0;
		$ctx['frac'] = $ctx['fi'] / max( 1, count( $ctx['files'] ) );
		if ( microtime( true ) > $end && $ctx['fi'] < count( $ctx['files'] ) ) {
			return false;
		}
	}
	n4s_bk_log( $job, sprintf( n4s_t( 'Datenbank: %1$d Anweisungen, %2$d Fehler', 'Database: %1$d statements, %2$d errors' ), $ctx['stmts'], $ctx['err'] ), $ctx['err'] ? 'warn' : 'info' );
	// Eigene Einstellungen sofort zurücksetzen, damit ein folgender Schritt (und diese Seite) wieder gelten.
	n4s_bk_restore_options_back( $job );
	wp_cache_flush();
	return true;
}

/** Anderes Tabellenpräfix: Rollen- und Benutzer-Schlüssel anpassen. */
function n4s_bk_ph_prefix( &$job ) {
	global $wpdb;
	$set = $job['setdata'];
	$old = $set['prefix'];
	$new = $wpdb->prefix;
	$wpdb->query( $wpdb->prepare( "UPDATE `{$new}options` SET option_name=%s WHERE option_name=%s", $new . 'user_roles', $old . 'user_roles' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( $wpdb->prepare( "UPDATE `{$new}usermeta` SET meta_key=CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE meta_key LIKE %s", $new, strlen( $old ) + 1, $wpdb->esc_like( $old ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	n4s_bk_log( $job, n4s_t( 'Tabellenpräfix angepasst', 'Table prefix adjusted' ) );
	return true;
}

/**
 * Suchen und Ersetzen mit Beachtung serialisierter Daten. Serialisierte Werte werden als Zeichenkette bearbeitet (Längenangaben
 * s:N:"…" werden neu berechnet), ohne unserialize(): so gehen auch Objekte und Klassen, die gerade nicht geladen sind
 * (unserialize mit allowed_classes=false liefert unvollständige Objekte, deren Änderung einen Fehler auslöst).
 */
function n4s_bk_sr_value( $v, $pairs ) {
	if ( ! is_string( $v ) || '' === $v ) {
		return $v;
	}
	if ( is_serialized( $v ) ) {
		return n4s_bk_sr_serialized( $v, $pairs );
	}
	foreach ( $pairs as $p ) {
		$v = str_replace( $p[0], $p[1], $v );
	}
	return $v;
}

function n4s_bk_sr_serialized( $s, $pairs ) {
	$out = '';
	$i   = 0;
	$n   = strlen( $s );
	while ( $i < $n ) {
		$j = strpos( $s, 's:', $i );
		if ( false === $j ) {
			$out .= substr( $s, $i );
			break;
		}
		$out .= substr( $s, $i, $j - $i );
		if ( preg_match( '/\Gs:(\d+):"/', $s, $m, 0, $j ) ) {
			$len   = (int) $m[1];
			$start = $j + strlen( $m[0] );
			if ( $start + $len + 2 <= $n && '";' === substr( $s, $start + $len, 2 ) ) {
				$new  = n4s_bk_sr_value( substr( $s, $start, $len ), $pairs );
				$out .= 's:' . strlen( $new ) . ':"' . $new . '";';
				$i    = $start + $len + 2;
				continue;
			}
		}
		$out .= 's:';
		$i    = $j + 2;
	}
	return $out;
}

function n4s_bk_ph_sr( &$job, $end ) {
	global $wpdb;
	$set  = $job['setdata'];
	$ctx  = &$job['ctx'];
	$pairs = array();
	foreach ( array( 'site', 'home' ) as $k ) {
		$a = rtrim( $set[ $k ], '/' );
		$b = rtrim( $job['cur'][ $k ], '/' );
		if ( $a !== $b ) {
			$variants = array( $a );
			$other    = ( 0 === strpos( $a, 'https://' ) ) ? 'http://' . substr( $a, 8 ) : ( ( 0 === strpos( $a, 'http://' ) ) ? 'https://' . substr( $a, 7 ) : '' );
			if ( '' !== $other ) { // auch die andere Schreibweise (http/https) der alten Adresse, z. B. in Beispielseiten
				$variants[] = $other;
			}
			foreach ( $variants as $va ) {
				$pairs[ $va ]                             = array( $va, $b );
				$pairs[ str_replace( '/', '\\/', $va ) ] = array( str_replace( '/', '\\/', $va ), str_replace( '/', '\\/', $b ) );
			}
		}
	}
	$pairs = array_values( $pairs );
	if ( ! $pairs ) {
		return true;
	}
	if ( ! isset( $ctx['tables'] ) ) {
		$ctx['tables'] = array_values( array_filter( (array) $wpdb->get_col( 'SHOW TABLES' ), function ( $t ) use ( $wpdb ) { return 0 === strpos( $t, $wpdb->prefix ); } ) );
		$ctx['ti']     = 0;
		$ctx['off']    = 0;
		$ctx['chg']    = 0;
	}
	while ( $ctx['ti'] < count( $ctx['tables'] ) ) {
		$t    = $ctx['tables'][ $ctx['ti'] ];
		$q    = '`' . str_replace( '`', '``', $t ) . '`';
		$cols = (array) $wpdb->get_results( 'SHOW COLUMNS FROM ' . $q, ARRAY_A );
		$pk   = array();
		$txt  = array();
		foreach ( $cols as $c ) {
			if ( 'PRI' === $c['Key'] ) {
				$pk[] = $c['Field'];
			}
			if ( preg_match( '/^(var)?char|text$/i', $c['Type'] ) && 'guid' !== $c['Field'] ) {
				$txt[] = $c['Field'];
			}
		}
		if ( $pk && $txt && ( $t !== $wpdb->prefix . 'options' || true ) ) {
			while ( true ) {
				$rows = $wpdb->get_results( 'SELECT * FROM ' . $q . ' ORDER BY ' . implode( ',', array_map( function ( $c ) { return '`' . $c . '`'; }, $pk ) ) . ' LIMIT ' . (int) $ctx['off'] . ',200', ARRAY_A );
				if ( ! $rows ) {
					break;
				}
				foreach ( $rows as $r ) {
					if ( $t === $wpdb->prefix . 'options' && 0 === strpos( (string) $r['option_name'], 'n4s_backup' ) ) {
						continue;
					}
					$upd = array();
					foreach ( $txt as $c ) {
						if ( null === $r[ $c ] ) {
							continue;
						}
						$n = n4s_bk_sr_value( $r[ $c ], $pairs );
						if ( $n !== $r[ $c ] ) {
							$upd[ $c ] = $n;
						}
					}
					if ( $upd ) {
						$where = array();
						foreach ( $pk as $c ) {
							$where[ $c ] = $r[ $c ];
						}
						$wpdb->update( $t, $upd, $where );
						++$ctx['chg'];
					}
				}
				$ctx['off'] += count( $rows );
				if ( microtime( true ) > $end ) {
					$ctx['frac'] = $ctx['ti'] / max( 1, count( $ctx['tables'] ) );
					return false;
				}
			}
		}
		++$ctx['ti'];
		$ctx['off'] = 0;
		if ( microtime( true ) > $end ) {
			$ctx['frac'] = $ctx['ti'] / max( 1, count( $ctx['tables'] ) );
			return false;
		}
	}
	n4s_bk_log( $job, sprintf( n4s_t( 'Adressen ersetzt in %d Zeilen', 'Addresses replaced in %d rows' ), $ctx['chg'] ) );
	return true;
}

/** Ziel-Ordner einer Datei-Sicherung. */
function n4s_bk_ph_rfiles( &$job, $end, $part ) {
	$set   = $job['setdata'];
	$roots = n4s_bk_roots();
	$root  = $roots[ $part ];
	$dir   = n4s_bk_dir();
	$ctx   = &$job['ctx'];
	if ( ! class_exists( 'ZipArchive' ) ) {
		return new WP_Error( 'n4s_bk_zip', n4s_t( 'Die PHP-Erweiterung „zip“ fehlt.', 'The PHP extension "zip" is missing.' ) );
	}
	if ( ! isset( $ctx['files'] ) ) {
		$files = array();
		foreach ( $set['parts'] as $f => $p ) {
			if ( $p['part'] === $part ) {
				$files[] = $f;
			}
		}
		natsort( $files );
		$ctx['files'] = array_values( $files );
		$ctx['fi']    = 0;
		$ctx['ei']    = 0;
		$ctx['n']     = 0;
		$ctx['skip']  = 0;
	}
	$own  = rtrim( n4s_bk_dir( false ), '/\\' );
	while ( $ctx['fi'] < count( $ctx['files'] ) ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $dir . '/' . $ctx['files'][ $ctx['fi'] ] ) ) {
			return new WP_Error( 'n4s_bk_zip', n4s_t( 'ZIP-Datei nicht lesbar: ', 'ZIP file not readable: ' ) . $ctx['files'][ $ctx['fi'] ] );
		}
		$cnt = $zip->numFiles;
		while ( $ctx['ei'] < $cnt ) {
			$name = $zip->getNameIndex( $ctx['ei'] );
			++$ctx['ei'];
			$clean = str_replace( '\\', '/', (string) $name );
			if ( '' === $clean || '/' === substr( $clean, -1 ) || false !== strpos( $clean, '..' ) || '/' === $clean[0] || preg_match( '/^[A-Za-z]:/', $clean ) || false !== strpos( $clean, "\0" ) ) {
				++$ctx['skip'];
				continue;
			}
			// Das laufende Plugin und der Sicherungsordner werden nicht überschrieben.
			$target = $root . '/' . $clean;
			if ( 'plugins' === $part && 0 === strpos( $clean, basename( dirname( N4S_APPS_FILE ) ) . '/' ) ) {
				++$ctx['skip'];
				continue;
			}
			if ( 0 === strpos( $target, $own . '/' ) ) {
				++$ctx['skip'];
				continue;
			}
			if ( preg_match( '/\.(php\d?|phtml|phar)$/i', $clean ) && 'uploads' === $part ) {
				++$ctx['skip']; // in Uploads gehören keine PHP-Dateien.
				continue;
			}
			wp_mkdir_p( dirname( $target ) );
			$in = $zip->getStream( $name );
			if ( $in ) {
				$out = fopen( $target, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				if ( $out ) {
					stream_copy_to_stream( $in, $out );
					fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					++$ctx['n'];
				} else {
					++$ctx['skip'];
					n4s_bk_log( $job, n4s_t( 'Nicht schreibbar: ', 'Not writable: ' ) . $clean, 'warn' );
				}
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			if ( 0 === $ctx['n'] % 50 && microtime( true ) > $end ) {
				$zip->close();
				$ctx['frac'] = ( $ctx['fi'] + $ctx['ei'] / max( 1, $cnt ) ) / count( $ctx['files'] );
				return false;
			}
		}
		$zip->close();
		++$ctx['fi'];
		$ctx['ei'] = 0;
	}
	n4s_bk_log( $job, sprintf( n4s_t( '%1$s: %2$d Dateien wiederhergestellt, %3$d übersprungen', '%1$s: %2$d files restored, %3$d skipped' ), n4s_bk_part_names()[ $part ], $ctx['n'], $ctx['skip'] ) );
	return true;
}

function n4s_bk_ph_finish( &$job ) {
	flush_rewrite_rules( false );
	wp_cache_flush();
	n4s_bk_log( $job, n4s_t( 'Fertig. Bitte Seite und Anmeldung prüfen; bei Änderungen an Benutzern ist eine neue Anmeldung nötig.', 'Done. Please check the site and login; if users changed, log in again.' ) );
	return true;
}

/* ------------------------------------------------------------------ Zeitpläne (WP-Cron) */

/** Nächster Zeitpunkt „HH:MM“ der Website-Zeit nach jetzt. */
function n4s_bk_next_time( $hhmm ) {
	if ( ! preg_match( '/^(\d{1,2}):(\d{2})$/', (string) $hhmm, $m ) ) {
		$m = array( 0, 3, 0 );
	}
	$tz  = wp_timezone();
	$now = new DateTimeImmutable( 'now', $tz );
	$t   = $now->setTime( min( 23, (int) $m[1] ), min( 59, (int) $m[2] ), 0 );
	if ( $t <= $now ) {
		$t = $t->modify( '+1 day' );
	}
	return $t->getTimestamp();
}

function n4s_bk_reschedule() {
	$o  = n4s_bk_opt();
	$iv = n4s_bk_intervals();
	foreach ( array( 'files' => 'n4s_backup_files', 'db' => 'n4s_backup_db' ) as $k => $hook ) {
		wp_clear_scheduled_hook( $hook );
		$e = $o[ $k . '_every' ];
		if ( isset( $iv[ $e ] ) && '' !== $iv[ $e ][1] ) {
			$first = $iv[ $e ][2] >= DAY_IN_SECONDS ? n4s_bk_next_time( $o[ $k . '_time' ] ) : time() + 300;
			wp_schedule_event( $first, $iv[ $e ][1], $hook );
		}
	}
}

add_action(
	'init',
	function () {
		$o = n4s_bk_opt();
		foreach ( array( 'files' => 'n4s_backup_files', 'db' => 'n4s_backup_db' ) as $k => $hook ) {
			if ( 'off' !== $o[ $k . '_every' ] && ! wp_next_scheduled( $hook ) ) {
				n4s_bk_reschedule();
				break;
			}
		}
	}
);

/** Zeitplan ausgelöst: Auftrag starten, bei laufendem Auftrag in 10 Minuten noch einmal versuchen. */
function n4s_bk_cron_start( $kind ) {
	$o = n4s_bk_opt();
	if ( 'files' === $kind ) {
		$parts = array_keys( array_filter( $o['file_parts'] ) );
	} else {
		$parts = array( 'db' );
	}
	if ( n4s_bk_running() ) {
		wp_schedule_single_event( time() + 600, 'n4s_backup_' . $kind . '_retry' );
		return;
	}
	n4s_bk_start_backup( $parts, 'schedule' );
	n4s_bk_run( 15 );
	$j = n4s_bk_job_get();
	if ( $j && 'running' === $j['state'] ) {
		n4s_bk_schedule_tick( 10 );
		spawn_cron();
	}
}

add_action( 'n4s_backup_files', function () { n4s_bk_cron_start( 'files' ); } );
add_action( 'n4s_backup_db', function () { n4s_bk_cron_start( 'db' ); } );
add_action( 'n4s_backup_files_retry', function () { n4s_bk_cron_start( 'files' ); } );
add_action( 'n4s_backup_db_retry', function () { n4s_bk_cron_start( 'db' ); } );

/** Weiterlaufen eines Auftrags im Hintergrund (wenn niemand die Seite offen hat). */
add_action(
	'n4s_backup_tick',
	function () {
		$j = n4s_bk_job_get();
		if ( ! $j || 'running' !== $j['state'] ) {
			return;
		}
		if ( time() - (int) $j['updated'] < 30 ) {
			wp_schedule_single_event( time() + 30, 'n4s_backup_tick' );
			return;
		}
		n4s_bk_run( 20 );
		$j = n4s_bk_job_get();
		if ( $j && 'running' === $j['state'] ) {
			wp_schedule_single_event( time() + 10, 'n4s_backup_tick' );
			spawn_cron();
		}
	}
);

/* ------------------------------------------------------------------ Sicherung vor Updates */

add_filter(
	'upgrader_pre_install',
	function ( $response, $extra ) {
		static $done = false;
		$o = n4s_bk_opt();
		if ( $done || ! $o['pre_update'] || is_wp_error( $response ) || n4s_bk_running() ) {
			return $response;
		}
		$done  = true;
		$only  = array();
		$parts = array( 'db' );
		$what  = isset( $extra['type'] ) ? $extra['type'] : 'core';
		if ( 'plugin' === $what && ! empty( $extra['plugin'] ) ) {
			$parts[]         = 'plugins';
			$only['plugins'] = array( false !== strpos( $extra['plugin'], '/' ) ? dirname( $extra['plugin'] ) : $extra['plugin'] );
		} elseif ( 'theme' === $what && ! empty( $extra['theme'] ) ) {
			$parts[]        = 'themes';
			$only['themes'] = array( $extra['theme'] );
		}
		$r = n4s_bk_start_backup( $parts, 'preupdate', array( 'only' => $only, 'label' => n4s_t( 'vor Update: ', 'before update: ' ) . $what ) );
		if ( ! is_wp_error( $r ) ) {
			$t = time();
			do {
				$s = n4s_bk_run( 25 );
			} while ( 'running' === $s['state'] && empty( $s['busy'] ) && time() - $t < 90 );
		}
		return $response;
	},
	10,
	2
);

/* ------------------------------------------------------------------ Aufträge von der Oberfläche */

/** Auftrag fortsetzen oder abfragen: mit Anmeldung und Nonce oder (auch nach einer Wiederherstellung der Benutzer) mit dem Schlüssel des laufenden Auftrags. */
function n4s_bk_ajax() {
	$op  = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	$tok = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	$j   = n4s_bk_job_get();
	$ok  = false;
	if ( in_array( $op, array( 'step', 'status' ), true ) && $j && ! empty( $j['token'] ) && '' !== $tok && hash_equals( (string) $j['token'], $tok ) ) {
		$ok = true;
	} elseif ( current_user_can( 'manage_options' ) && wp_verify_nonce( isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '', 'n4s_backup' ) ) {
		$ok = true;
	}
	if ( ! $ok ) {
		wp_send_json_error( array( 'message' => n4s_t( 'Keine Berechtigung.', 'Permission denied.' ) ), 403 );
	}
	n4s_bk_ajax_do( $op );
}

add_action( 'wp_ajax_n4s_backup', 'n4s_bk_ajax' );
add_action( 'wp_ajax_nopriv_n4s_backup', 'n4s_bk_ajax' );

function n4s_bk_ajax_do( $op ) {
	{
		if ( 'start' === $op ) {
			$parts = isset( $_POST['parts'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['parts'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$r     = n4s_bk_start_backup( $parts, 'manual', array( 'full' => ! empty( $_POST['full'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( array( 'message' => $r->get_error_message() ) );
			}
			wp_send_json_success( n4s_bk_summary( $r ) );
		}
		if ( 'restore' === $op ) {
			$parts = isset( $_POST['parts'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['parts'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$set   = isset( $_POST['set'] ) ? sanitize_text_field( wp_unslash( $_POST['set'] ) ) : '';
			$opts  = array( 'sr' => ! empty( $_POST['sr'] ), 'pass' => isset( $_POST['pass'] ) ? (string) wp_unslash( $_POST['pass'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( ! empty( $_POST['pre'] ) && in_array( 'db', $parts, true ) ) { // Sicherung der Datenbank vorweg
				$r = n4s_bk_start_backup( array( 'db' ), 'prerestore', array( 'label' => n4s_t( 'vor Wiederherstellung', 'before restore' ), 'chain' => array( 'set' => $set, 'parts' => $parts, 'opts' => $opts ) ) );
			} else {
				$r = n4s_bk_start_restore( $set, $parts, $opts );
			}
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( array( 'message' => $r->get_error_message() ) );
			}
			wp_send_json_success( n4s_bk_summary( $r ) );
		}
		if ( 'step' === $op ) {
			wp_send_json_success( n4s_bk_run() );
		}
		if ( 'status' === $op ) {
			wp_send_json_success( n4s_bk_summary( n4s_bk_job_get() ) );
		}
		if ( 'cancel' === $op ) {
			$j = n4s_bk_job_get();
			if ( $j && 'running' === $j['state'] ) {
				$j['state'] = 'cancelled';
				n4s_bk_log( $j, n4s_t( 'Abgebrochen', 'Cancelled' ), 'warn' );
				n4s_bk_job_end( $j );
				$j['state'] = 'cancelled';
				n4s_bk_job_put( $j );
			}
			wp_send_json_success( n4s_bk_summary( n4s_bk_job_get() ) );
		}
		wp_send_json_error( array( 'message' => 'bad request' ), 400 );
	}
}

if ( is_admin() ) {
	require_once N4S_APPS_DIR . 'includes/backup-ui.php';
}
