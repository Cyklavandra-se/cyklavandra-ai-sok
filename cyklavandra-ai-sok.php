<?php
/**
 * Plugin Name: Cykla & Vandra – AI-sök
 * Description: Fritextsökning med AI som matchar kundens önskemål mot taggade resor. Stöder WPML (en katalog per språk). Använd shortcoden [cv_ai_sok] på valfri sida.
 * Version:     1.23.0
 * Author:      Cykla & Vandra
 * Text Domain: cvai
 * Requires PHP: 7.4
 * Requires at least: 5.8
 * Update URI:  https://github.com/Cyklavandra-se/cyklavandra-ai-sok
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Skydd om pluginen råkar finnas installerad två gånger (t.ex. "Source code"-zip från GitHub).
if ( defined( 'CVAI_VERSION' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p><strong>AI-sök</strong> är installerad två gånger. Avaktivera och radera den ena kopian under Tillägg.</p></div>';
		}
	);
	return;
}

define( 'CVAI_VERSION', '1.23.0' );
define( 'CVAI_DB_VERSION', '5' );
define( 'CVAI_FILE', __FILE__ );
define( 'CVAI_URL', plugin_dir_url( __FILE__ ) );

require_once __DIR__ . '/includes/i18n.php';
require_once __DIR__ . '/cyklavandra-meny.php';
require_once __DIR__ . '/includes/updater.php';

/* -------------------------------------------------------------------------
 * Inställningar
 * ---------------------------------------------------------------------- */

function cvai_defaults() {
	return array(
		'api_key'        => '',
		'model'          => 'claude-sonnet-5-5',
		'trip_tags'      => 'guidad, självguidad',
		'include_events' => 1,
		'include_dests'  => 1,
		'catalog_mode'   => 'full',  // full = hela texten per resa, slim = bantad faktarad
		'prefilter'      => 0,       // sortera bort uppenbart fel aktivitet/land före anropet
		'cache_ttl'      => '5m',    // off, 5m eller 1h (prompt-cachning hos Anthropic)
		'dest_parent'    => 'information/hitta-resa/destinationer',
		'rate_per_hour'  => 20,
		'daily_cap'      => 500,
		'examples'       => "Vi är 6 personer som vill vandra i Italien i oktober. Vi är ganska duktiga vandrare och har gått i Österrike många somrar.\nTvå pensionärer som vill cykla lugnt i maj, gärna med vin och god mat.\nJag vill på en guidad vandringsresa i höst och slippa planera själv.\nFamilj med två tonåringar som vill vandra i bergen i juli.",
		'extra_rules'    => '',
		'log_enabled'    => 1,
		'log_months'     => 12,
		'kr_per_usd'     => 10,      // växelkurs för kostnaden i sökhistoriken
		'examples_by_lang' => array(),
		'texts_by_lang'  => array(),   // egna texter per språk, nyckel => text; tomt = inbyggd text
		'max_hits'       => 4,
		'max_alts'       => 2,
		'color_text'     => '#1f2a24',
		'color_muted'    => '#5d6a62',
		'color_button'   => '#2f5d46',
		'color_btn_text' => '#ffffff',
		'color_accent'   => '#c8692c',
		'color_card'     => '#ffffff',
		'color_border'   => '#e2ddd0',
		'radius'         => 14,
		'show_images'    => 1,
	);
}

function cvai_color_keys() {
	return array(
		'color_text'     => array( 'Textfärg', 'Texten kunden skriver och texten i resultaten.' ),
		'color_muted'    => array( 'Dämpad text', 'Platshållartext, tips och små etiketter.' ),
		'color_button'   => array( 'Knappfärg', 'Sökknappen, nivå-etiketter i tolkningen och "Därför passar den".' ),
		'color_btn_text' => array( 'Knappens textfärg', '' ),
		'color_accent'   => array( 'Länkfärg', '"Läs mer och boka".' ),
		'color_card'     => array( 'Bakgrund sökruta och kort', '' ),
		'color_border'   => array( 'Ramfärg', '' ),
	);
}

function cvai_opt( $key ) {
	// Tillfälliga värden för ett enskilt testanrop (jämförelsesidan) – påverkar inte kunderna.
	if ( isset( $GLOBALS['cvai_override'] ) && array_key_exists( $key, $GLOBALS['cvai_override'] ) ) {
		return $GLOBALS['cvai_override'][ $key ];
	}
	$opts = wp_parse_args( get_option( 'cvai_options', array() ), cvai_defaults() );
	if ( 'api_key' === $key && defined( 'CVAI_API_KEY' ) && CVAI_API_KEY ) {
		return CVAI_API_KEY;
	}
	return isset( $opts[ $key ] ) ? $opts[ $key ] : null;
}

/* -------------------------------------------------------------------------
 * WPML-hjälpare (fungerar också utan WPML)
 * ---------------------------------------------------------------------- */

function cvai_has_wpml() {
	return defined( 'ICL_SITEPRESS_VERSION' ) || has_filter( 'wpml_current_language' );
}

function cvai_current_lang() {
	$lang = apply_filters( 'wpml_current_language', null );
	if ( ! $lang ) {
		$lang = substr( get_locale(), 0, 2 );
	}
	return sanitize_key( $lang );
}

function cvai_default_lang() {
	$lang = apply_filters( 'wpml_default_language', null );
	return $lang ? sanitize_key( $lang ) : substr( get_locale(), 0, 2 );
}

/** Aktiva språk: [ 'sv' => 'Svenska', 'no' => 'Norsk bokmål', ... ] */
function cvai_active_langs() {
	$langs = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
	$out   = array();
	if ( is_array( $langs ) && $langs ) {
		foreach ( $langs as $code => $l ) {
			$out[ $code ] = $l['translated_name'] ?? ( $l['native_name'] ?? $code );
		}
	} else {
		$out[ cvai_current_lang() ] = cvai_lang_name( cvai_current_lang() );
	}
	return $out;
}

/** Kör $fn med WPML växlat till $lang, och växla sedan tillbaka. */
function cvai_in_lang( $lang, $fn ) {
	if ( ! cvai_has_wpml() || ! $lang ) {
		return $fn();
	}
	$prev = cvai_current_lang();
	do_action( 'wpml_switch_language', $lang );
	try {
		return $fn();
	} finally {
		do_action( 'wpml_switch_language', $prev );
	}
}

/* -------------------------------------------------------------------------
 * Aktivering / uppgradering av loggtabell
 * ---------------------------------------------------------------------- */

register_activation_hook( __FILE__, 'cvai_install' );
add_action( 'plugins_loaded', 'cvai_maybe_upgrade' );

/** Engångsbyte från Haiku till Sonnet 5.5 (1.4.11). Ett annat val i inställningarna lämnas orört. */
add_action(
	'plugins_loaded',
	function () {
		if ( get_option( 'cvai_model_switch_1411' ) ) {
			return;
		}
		$o = get_option( 'cvai_options', array() );
		if ( is_array( $o ) && ( $o['model'] ?? '' ) === 'claude-haiku-5-5' ) {
			$o['model'] = 'claude-sonnet-5-5';
			update_option( 'cvai_options', $o );
		}
		update_option( 'cvai_model_switch_1411', 1, false );
	}
);

function cvai_maybe_upgrade() {
	if ( get_option( 'cvai_db_version' ) !== CVAI_DB_VERSION ) {
		cvai_install();
	}
}

function cvai_install() {
	global $wpdb;
	$table   = $wpdb->prefix . 'cvai_log';
	$charset = $wpdb->get_charset_collate();
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta(
		"CREATE TABLE $table (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created DATETIME NOT NULL,
			lang VARCHAR(10) NOT NULL DEFAULT '',
			query TEXT NOT NULL,
			hits TEXT NULL,
			interpretation TEXT NULL,
			ms INT UNSIGNED NOT NULL DEFAULT 0,
			tokens_in INT UNSIGNED NOT NULL DEFAULT 0,
			tokens_out INT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'ok',
			visitor VARCHAR(16) NOT NULL DEFAULT '',
			clicks TEXT NULL,
			PRIMARY KEY  (id),
			KEY created (created)
		) $charset;"
	);
	// Bevakningar: kunder som vill ha besked när en resa de sökte finns (DB-version 5).
	$watch = $wpdb->prefix . 'cvai_watch';
	dbDelta(
		"CREATE TABLE $watch (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created DATETIME NOT NULL,
			email VARCHAR(190) NOT NULL DEFAULT '',
			lang VARCHAR(10) NOT NULL DEFAULT '',
			query TEXT NOT NULL,
			query_sv TEXT NULL,
			place VARCHAR(190) NOT NULL DEFAULT '',
			place_key VARCHAR(100) NOT NULL DEFAULT '',
			activity VARCHAR(100) NOT NULL DEFAULT '',
			type VARCHAR(10) NOT NULL DEFAULT '',
			log_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'aktiv',
			notified DATETIME NULL,
			PRIMARY KEY  (id),
			KEY email (email),
			KEY place_key (place_key)
		) $charset;"
	);
	if ( false === get_option( 'cvai_options' ) ) {
		add_option( 'cvai_options', cvai_defaults() );
	}
	update_option( 'cvai_db_version', CVAI_DB_VERSION );
}

/* -------------------------------------------------------------------------
 * Resekatalogen (en per språk)
 * ---------------------------------------------------------------------- */

/** Känner igen svårighetstaggar även när WPML gett översatta slugs, t.ex. hike2-2 eller hike2-no. */
function cvai_level_from_slug( $slug ) {
	if ( preg_match( '/^(hike|bike)([1-4])(?:$|[-_])/', $slug, $m ) ) {
		return array( 'type' => $m[1], 'n' => (int) $m[2] );
	}
	return null;
}

/**
 * Taggens motsvarighet på huvudspråket (svenska) via WPML, som array( name, slug ).
 * Läses direkt ur terms-tabellen så att WPML:s språkfilter inte byter tillbaka termen.
 * Ger null utan WPML, när taggen redan är på huvudspråket eller saknar koppling.
 */
function cvai_tag_source( $term ) {
	static $cache = array();
	$id = (int) $term->term_id;
	if ( array_key_exists( $id, $cache ) ) {
		return $cache[ $id ];
	}
	$cache[ $id ] = null;
	if ( ! cvai_has_wpml() ) {
		return null;
	}
	$default = apply_filters( 'wpml_default_language', null );
	if ( ! $default ) {
		return null;
	}
	$src = (int) apply_filters( 'wpml_object_id', $id, 'post_tag', false, $default );
	if ( $src && $src !== $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT name, slug FROM {$wpdb->terms} WHERE term_id = %d", $src ) );
		if ( $row ) {
			$cache[ $id ] = array(
				'name' => (string) $row->name,
				'slug' => (string) $row->slug,
			);
		}
	}
	return $cache[ $id ];
}

/** Namnen att jämföra mot ordlistan: taggens eget namn + den svenska motsvarigheten. */
function cvai_tag_names( $term ) {
	$names = array( mb_strtolower( $term->name ) );
	$src   = cvai_tag_source( $term );
	if ( $src ) {
		$names[] = mb_strtolower( $src['name'] );
	}
	return array_values( array_unique( $names ) );
}

/** Ord som betyder guidad / på egen hand / vandring / cykel / land på olika språk. */
function cvai_vocab() {
	return array(
		'guided'  => array( 'guidad', 'guidet', 'guidede', 'guided', 'geführt', 'gefuhrt', 'opastettu', 'begeleid', 'guidé', 'guidée', 'guiado', 'guiada', 'guiat', 'guiada', 'con guía', 'amb guia' ),
		'self'    => array( 'självguidad', 'sjalvguidad', 'selvguidet', 'selvguidede', 'self-guided', 'selfguided', 'individuell', 'omatoiminen', 'zelfgeleid', 'en liberté', 'autoguidé', 'autoguiado', 'autoguiada', 'autoguiat', 'por libre', 'pel teu compte' ),
		'hike'    => array( 'vandra', 'vandring', 'vandre', 'fottur', 'hike', 'hiking', 'walking', 'wandern', 'wandelen', 'vaellus', 'randonnée', 'senderismo', 'senderisme', 'caminar', 'caminata', 'caminada', 'trekking' ),
		'bike'    => array( 'cykla', 'cykel', 'sykle', 'sykkel', 'sykling', 'cykle', 'cycling', 'bike', 'radfahren', 'fietsen', 'pyöräily', 'vélo', 'bicicleta', 'ciclismo', 'cicloturismo', 'cicloturisme', 'bici' ),
		'country' => array( 'italien', 'italia', 'italy', 'spanien', 'spania', 'spain', 'frankrike', 'france', 'frankreich', 'portugal', 'österrike', 'østerrike', 'østrig', 'austria', 'österreich', 'tyskland', 'germany', 'deutschland', 'grekland', 'hellas', 'grækenland', 'greece', 'slovenien', 'slovenia', 'kroatien', 'kroatia', 'croatia', 'schweiz', 'sveits', 'switzerland', 'holland', 'nederland', 'belgien', 'belgia', 'danmark', 'sverige', 'norge', 'skottland', 'scotland', 'uk', 'malta', 'bulgarien', 'bulgaria', 'kanarieöarna', 'kanariøyene', 'mallorca', 'costa brava', 'garda', 'kap verde', 'costa rica', 'kuba', 'cuba', 'peru', 'ungern', 'ungarn', 'hungary', 'unkari', 'hongarije', 'hongrie', 'ecuador', 'españa', 'espanya', 'francia', 'frança', 'àustria', 'alemania', 'alemanya', 'grecia', 'grècia', 'croacia', 'croàcia', 'suiza', 'suïssa', 'eslovenia', 'eslovènia', 'hungría', 'hongria', 'noruega', 'suecia', 'suècia', 'dinamarca', 'islandia', 'islàndia', 'escocia', 'escòcia', 'itàlia', 'canarias', 'canàries' ),
	);
}

/** Tag-id:n (i aktuellt språk) som markerar att en sida är en resa. */
function cvai_trip_tag_ids( $lang ) {
	$ids   = array();
	$names = array_filter( array_map( 'trim', explode( ',', (string) cvai_opt( 'trip_tags' ) ) ) );
	$names = array_merge( $names, cvai_vocab()['guided'], cvai_vocab()['self'] );

	foreach ( array_unique( $names ) as $t ) {
		foreach ( array( 'name', 'slug' ) as $field ) {
			$value = 'slug' === $field ? sanitize_title( $t ) : $t;
			$term  = get_term_by( $field, $value, 'post_tag' );
			if ( $term ) {
				$ids[] = (int) $term->term_id;
				// Översättningen av taggen i det språk vi bygger för.
				$tr = apply_filters( 'wpml_object_id', (int) $term->term_id, 'post_tag', false, $lang );
				if ( $tr ) {
					$ids[] = (int) $tr;
				}
			}
		}
	}
	return array_values( array_unique( array_filter( $ids ) ) );
}

function cvai_catalog_key( $lang ) {
	// Pluginversionen ingår så att katalogen byggs om efter en uppdatering.
	return 'cvai_catalog_' . $lang . '_' . (int) get_option( 'cvai_cat_ver', 1 ) . '_' . CVAI_VERSION;
}

/**
 * Bygger katalogen för ett språk: text till AI:n + kortdata till frontend.
 * Cachas i 24 timmar och töms när en sida eller tagg sparas.
 */
function cvai_get_catalog( $lang = null, $force = false ) {
	$lang = $lang ? sanitize_key( $lang ) : cvai_current_lang();
	$key  = cvai_catalog_key( $lang );

	if ( ! $force ) {
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
	}

	$catalog = cvai_in_lang(
		$lang,
		function () use ( $lang ) {
			return cvai_build_catalog( $lang );
		}
	);
	set_transient( $key, $catalog, DAY_IN_SECONDS );
	return $catalog;
}

function cvai_build_catalog( $lang ) {
	$cards   = array();
	$lines   = array();
	$items   = array();
	$vocab   = cvai_vocab();
	$tag_ids = cvai_trip_tag_ids( $lang );

	if ( $tag_ids ) {
		$posts = get_posts(
			array(
				'post_type'        => array( 'page', 'post', 'avada_portfolio' ),
				'post_status'      => 'publish',
				'numberposts'      => -1,
				'tag__in'          => $tag_ids,
				'suppress_filters' => false, // låter WPML filtrera fram rätt språk
			)
		);

		foreach ( $posts as $p ) {
			// Säkerhetsspärr om filtreringen inte slår igenom.
			$details = apply_filters( 'wpml_post_language_details', null, $p->ID );
			if ( is_array( $details ) && ! empty( $details['language_code'] ) && $details['language_code'] !== $lang ) {
				continue;
			}

			$tags   = wp_get_post_tags( $p->ID, array( 'fields' => 'all' ) );
			$names  = array();
			$levels = array();
			$land   = array();
			$form   = '';
			$akt    = array();

			foreach ( $tags as $t ) {
				// Nivå: taggens egen slug, annars den svenska motsvarighetens (om WPML översatt namnet).
				$src = cvai_tag_source( $t );
				$lvl = cvai_level_from_slug( $t->slug );
				if ( ! $lvl && $src ) {
					$lvl = cvai_level_from_slug( $src['slug'] );
				}
				if ( $lvl ) {
					$levels[] = cvai_level_label( $lvl['type'], $lvl['n'], $lang );
					continue;
				}
				// Övriga taggar: matcha både taggens eget namn och det svenska originalets,
				// så att nya språk fungerar utan att ordlistan behöver utökas.
				$lnames = cvai_tag_names( $t );
				$is     = function ( $list ) use ( $lnames ) {
					return (bool) array_intersect( $lnames, $list );
				};
				if ( $is( $vocab['country'] ) ) {
					$land[] = mb_convert_case( $t->name, MB_CASE_TITLE, 'UTF-8' );
				}
				if ( $is( $vocab['guided'] ) ) {
					$form = cvai_t( 'guided', $lang );
				} elseif ( $is( $vocab['self'] ) ) {
					$form = cvai_t( 'self_guided', $lang );
				}
				if ( $is( $vocab['hike'] ) ) {
					$akt['hike'] = cvai_t( 'hiking', $lang );
				} elseif ( $is( $vocab['bike'] ) ) {
					$akt['bike'] = cvai_t( 'cycling', $lang );
				}
				$names[] = $t->name;
			}

			$raw  = has_excerpt( $p ) ? $p->post_excerpt . ' ' . $p->post_content : $p->post_content;
			$text = cvai_clean_text( $raw, 700 );
			$key  = 'P' . $p->ID;

			$meta = array_slice( $land, 0, 2 );
			if ( $akt ) {
				$meta[] = implode( ' & ', $akt );
			}
			if ( $form ) {
				$meta[] = $form;
			}

			$cards[ $key ] = array(
				'title' => html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ),
				'url'   => get_permalink( $p ),
				'slug'  => get_post_field( 'post_name', $p ), // till GA4 (tour_slug)
				'img'   => get_the_post_thumbnail_url( $p, 'medium_large' ) ?: '',
				'meta'  => array_values( array_filter( $meta ) ),
				'level' => implode( ', ', $levels ),
				'land'  => array_values( array_unique( array_map( 'mb_strtolower', $land ) ) ),
			);

			$items[ $key ] = cvai_slim_item( $key, $cards[ $key ]['title'], $names, $levels, $land, $akt, $form, cvai_clean_text( $raw, 2000 ) );

			$lines[] = sprintf(
				'%s | %s | Taggar: %s | Nivå: %s | Text: %s',
				$key,
				$cards[ $key ]['title'],
				implode( ', ', $names ),
				$levels ? implode( ', ', $levels ) : '-',
				$text
			);
		}
	}

	// Kommande guidade avgångar från The Events Calendar.
	$event_lines = array();
	$event_slim  = array();
	if ( cvai_opt( 'include_events' ) && function_exists( 'tribe_get_events' ) ) {
		$events = tribe_get_events(
			array(
				'start_date'       => current_time( 'Y-m-d' ),
				'posts_per_page'   => 300,
				'eventDisplay'     => 'list',
				'suppress_filters' => false,
			)
		);
		foreach ( (array) $events as $e ) {
			$details = apply_filters( 'wpml_post_language_details', null, $e->ID );
			if ( is_array( $details ) && ! empty( $details['language_code'] ) && $details['language_code'] !== $lang ) {
				continue;
			}
			$key   = 'E' . $e->ID;
			$start = function_exists( 'tribe_get_start_date' ) ? tribe_get_start_date( $e, false, 'Y-m-d' ) : '';
			$end   = function_exists( 'tribe_get_end_date' ) ? tribe_get_end_date( $e, false, 'Y-m-d' ) : '';

			$cards[ $key ] = array(
				'title' => html_entity_decode( get_the_title( $e ), ENT_QUOTES, 'UTF-8' ),
				'url'   => get_permalink( $e ),
				'slug'  => get_post_field( 'post_name', $e ), // till GA4 (tour_slug)
				'img'   => get_the_post_thumbnail_url( $e, 'medium_large' ) ?: '',
				'meta'  => array( cvai_t( 'guided_departure', $lang ), trim( $start . ( $end && $end !== $start ? ' – ' . $end : '' ) ) ),
				'level' => '',
			);
			$event_lines[] = sprintf(
				'%s | %s | Datum: %s–%s | Text: %s',
				$key,
				$cards[ $key ]['title'],
				$start,
				$end,
				cvai_clean_text( $e->post_content, 300 )
			);
			$event_slim[] = sprintf( '%s | %s | %s–%s | %s', $key, $cards[ $key ]['title'], $start, $end, cvai_clean_text( $e->post_content, 90 ) );
		}
	}

	// Destinationssidor: undersidor (i alla nivåer) till sidan Destinationer.
	$dests      = array();
	$dest_lines = array();
	$dest_slim  = array();
	if ( cvai_opt( 'include_dests' ) ) {
		foreach ( cvai_destination_pages( $lang ) as $d ) {
			$key   = 'D' . $d['post']->ID;
			$title = html_entity_decode( get_the_title( $d['post'] ), ENT_QUOTES, 'UTF-8' );
			$land  = array();
			foreach ( array( $title, $d['parent'] ) as $n ) {
				$n = mb_strtolower( trim( (string) $n ) );
				if ( '' !== $n && in_array( $n, $vocab['country'], true ) ) {
					$land[] = $n;
				}
			}
			$dests[ $key ] = array(
				'title' => $title,
				'url'   => get_permalink( $d['post'] ),
				'img'   => get_the_post_thumbnail_url( $d['post'], 'medium_large' ) ?: '',
				'land'  => array_values( array_unique( $land ) ),
			);
			$raw                   = has_excerpt( $d['post'] ) ? $d['post']->post_excerpt . ' ' . $d['post']->post_content : $d['post']->post_content;
			$dests[ $key ]['text'] = cvai_clean_text( $raw, 170 );
			$dest_lines[]          = sprintf( '%s | %s | %s | %s', $key, $title, $d['parent'] ? $d['parent'] : '-', cvai_clean_text( $raw, 300 ) );
			$dest_slim[]           = sprintf( '%s | %s%s', $key, $title, $d['parent'] ? ' (' . $d['parent'] . ')' : '' );
		}
	}

	$text = "RESOR (id | namn | taggar | nivå | beskrivning):\n" . implode( "\n", $lines );
	if ( $event_lines ) {
		$text .= "\n\nKOMMANDE GUIDADE AVGÅNGAR MED DATUM (id | namn | datum | beskrivning):\n" . implode( "\n", $event_lines );
	}
	if ( $dest_lines ) {
		$text .= "\n\nDESTINATIONSSIDOR – inga resor, bara till fältet destinationer (id | namn | ingår i | beskrivning):\n" . implode( "\n", $dest_lines );
	}

	return array(
		'lang'   => $lang,
		'text'   => $text,
		'cards'  => $cards,
		'count'  => count( $lines ),
		'events' => count( $event_lines ),
		'dests'  => $dests,
		'items'  => $items,
		'slim'   => array(
			'events' => $event_slim,
			'dests'  => $dest_slim,
		),
		'built'  => current_time( 'mysql' ),
	);
}

/**
 * Publicerade undersidor (alla nivåer) till destinationssidan i aktuellt språk.
 * Sökvägen anges på huvudspråket; WPML ger översättningen.
 *
 * @return array<int, array{post: WP_Post, parent: string}>
 */
function cvai_destination_pages( $lang ) {
	$path = trim( (string) cvai_opt( 'dest_parent' ), '/' );
	if ( '' === $path ) {
		return array();
	}
	$root = get_page_by_path( $path );
	if ( ! $root ) {
		return array();
	}
	$root_id = (int) apply_filters( 'wpml_object_id', $root->ID, 'page', false, $lang );
	if ( ! $root_id ) {
		return array();
	}

	$out   = array();
	$queue = array( array( $root_id, '' ) );
	$depth = 0;
	while ( $queue && $depth < 4 && count( $out ) < 300 ) {
		$next = array();
		foreach ( $queue as $item ) {
			list( $parent_id, $parent_title ) = $item;
			$kids = get_posts(
				array(
					'post_type'        => 'page',
					'post_status'      => 'publish',
					'post_parent'      => $parent_id,
					'numberposts'      => -1,
					'orderby'          => 'menu_order title',
					'order'            => 'ASC',
					'suppress_filters' => false,
				)
			);
			foreach ( $kids as $k ) {
				$details = apply_filters( 'wpml_post_language_details', null, $k->ID );
				if ( is_array( $details ) && ! empty( $details['language_code'] ) && $details['language_code'] !== $lang ) {
					continue;
				}
				$out[]  = array( 'post' => $k, 'parent' => $parent_title );
				$next[] = array( $k->ID, html_entity_decode( get_the_title( $k ), ENT_QUOTES, 'UTF-8' ) );
			}
		}
		$queue = $next;
		$depth++;
	}
	return $out;
}

/* -------------------------------------------------------------------------
 * Bantad katalog + förfiltrering (för lägre kostnad per sökning)
 * ---------------------------------------------------------------------- */

/** Svenska månader i ordning, för att korta månadstaggar till intervall. */
function cvai_month_order() {
	return array( 'januari', 'februari', 'mars', 'april', 'maj', 'juni', 'juli', 'augusti', 'september', 'oktober', 'november', 'december' );
}

/** "maj, juni, juli, september" → "maj–jul, sep". */
function cvai_compress_months( $months ) {
	$order = cvai_month_order();
	$idx   = array();
	foreach ( $months as $m ) {
		$i = array_search( $m, $order, true );
		if ( false !== $i ) {
			$idx[] = $i;
		}
	}
	sort( $idx );
	$idx = array_values( array_unique( $idx ) );
	if ( count( $idx ) === 12 ) {
		return 'året runt';
	}
	$out = array();
	$n   = count( $idx );
	for ( $i = 0; $i < $n; $i++ ) {
		$a = $idx[ $i ];
		while ( $i + 1 < $n && $idx[ $i + 1 ] === $idx[ $i ] + 1 ) {
			$i++;
		}
		$b     = $idx[ $i ];
		$short = function ( $k ) use ( $order ) {
			return mb_substr( $order[ $k ], 0, 3 );
		};
		$out[] = $a === $b ? $short( $a ) : $short( $a ) . '–' . $short( $b );
	}
	return implode( ', ', $out );
}

/**
 * En resa i kort form: bara det som behövs för att välja resa, plus data för förfiltreringen.
 * Faktarutan på resesidorna (Typ av resa, Längd, Dagsetapper, Boende, Säsong, Pris) läses ut;
 * den allmänna texten om svårighetsgrad (samma på alla resor) och långa beskrivningar hoppas över.
 */
function cvai_slim_item( $key, $title, $tag_names, $levels, $land, $akt, $form, $text ) {
	$f   = array();
	$pat = array(
		'langd'   => '/Längd\s+(\d+\s*dagar)/u',
		'route'   => '/Start\s*[–-]\s*slut\s+(.+?)\s+Svårighetsgrad/u',
		'etapper' => '/Dagsetapper\s+(.+?)\s+Boende/u',
		'boende'  => '/Boende\s+(.+?)\s+Säsong/u',
		'sasong'  => '/Säsong\s+(.+?)\s+Pris från/u',
		'pris'    => '/Pris från\s+([\d\s.,]+\s*(?:€|kr|SEK|EUR))/u',
	);
	foreach ( $pat as $k => $re ) {
		if ( preg_match( $re, $text, $m ) ) {
			$f[ $k ] = trim( mb_substr( $m[1], 0, 90 ) );
		}
	}
	// Beskrivning: efter faktarutan ("Boka resan") om den finns, annars textens början.
	$desc = $text;
	$pos  = mb_strpos( $text, 'Boka resan' );
	if ( false !== $pos && isset( $f['langd'] ) ) {
		$desc = mb_substr( $text, $pos + 10 );
	}
	$limit = isset( $f['langd'] ) ? 160 : 260;
	$desc  = trim( $desc );
	if ( mb_strlen( $desc ) > $limit ) {
		$desc = preg_replace( '/\s+\S*$/u', '', mb_substr( $desc, 0, $limit ) ) . '…';
	}

	$order  = cvai_month_order();
	$months = array();
	$other  = array();
	$vocab  = cvai_vocab();
	$skip   = array_merge( $vocab['guided'], $vocab['self'], $vocab['hike'], $vocab['bike'] );
	foreach ( $tag_names as $n ) {
		$l = mb_strtolower( $n );
		if ( in_array( $l, $order, true ) ) {
			$months[] = $l;
		} elseif ( ! in_array( $l, $skip, true ) && ! in_array( $l, $vocab['country'], true ) && ! preg_match( '/^\d{4}$/', $l ) ) {
			$other[] = $n;
		}
	}

	$parts = array( $key, $title );
	if ( $land ) {
		$parts[] = implode( '/', $land );
	}
	$parts[] = implode( ' & ', $akt ) . ( $form ? ', ' . mb_strtolower( $form ) : '' );
	if ( $levels ) {
		$parts[] = implode( ', ', $levels );
	}
	foreach ( array( 'langd', 'route', 'etapper', 'boende', 'sasong', 'pris' ) as $k ) {
		if ( isset( $f[ $k ] ) ) {
			$parts[] = ( 'pris' === $k ? 'från ' : ( 'sasong' === $k ? 'säsong ' : '' ) ) . $f[ $k ];
		}
	}
	if ( $months ) {
		$parts[] = 'månader: ' . cvai_compress_months( $months );
	}
	if ( $other ) {
		$parts[] = 'taggar: ' . implode( ', ', $other );
	}
	if ( '' !== $desc ) {
		$parts[] = $desc;
	}

	$all_tags = array_map( 'mb_strtolower', $tag_names );
	return array(
		'line'  => implode( ' | ', array_filter( $parts, 'strlen' ) ),
		'land'  => array_values( array_unique( array_map( 'mb_strtolower', $land ) ) ),
		'hike'  => isset( $akt['hike'] ),
		'bike'  => isset( $akt['bike'] ),
		'tags'  => $all_tags,
		'title' => mb_strtolower( $title ),
	);
}

/** Regioner som inte är taggar, kopplade till land (för förfiltreringen). */
function cvai_region_countries() {
	return array(
		'toscana' => 'italien', 'piemonte' => 'italien', 'apulien' => 'italien', 'puglia' => 'italien', 'sicilien' => 'italien',
		'sardinien' => 'italien', 'dolomiterna' => 'italien', 'sydtyrolen' => 'italien', 'amalfi' => 'italien', 'cinque terre' => 'italien',
		'umbrien' => 'italien', 'ligurien' => 'italien', 'veneto' => 'italien', 'capri' => 'italien', 'gardasjön' => 'italien',
		'provence' => 'frankrike', 'bretagne' => 'frankrike', 'normandie' => 'frankrike', 'alsace' => 'frankrike', 'bourgogne' => 'frankrike',
		'loire' => 'frankrike', 'korsika' => 'frankrike', 'dordogne' => 'frankrike',
		'andalusien' => 'spanien', 'baskien' => 'spanien', 'rioja' => 'spanien', 'katalonien' => 'spanien', 'galicien' => 'spanien',
		'teneriffa' => 'spanien', 'gran canaria' => 'spanien', 'la gomera' => 'spanien', 'lanzarote' => 'spanien', 'la palma' => 'spanien',
		'madeira' => 'portugal', 'azorerna' => 'portugal', 'algarve' => 'portugal', 'kreta' => 'grekland', 'tyrolen' => 'österrike',
		'bayern' => 'tyskland', 'schwarzwald' => 'tyskland', 'skåne' => 'sverige', 'gotland' => 'sverige',
		// Öar och regioner på svenska och andra språk (1.17.0). Mallorca och Kanarieöarna är också egna "länder"
		// i ordlistan; här kopplas de dessutom till Spanien så att filtret inte släpps när de har få egna resor.
		'mallorca' => 'spanien', 'menorca' => 'spanien', 'ibiza' => 'spanien', 'formentera' => 'spanien', 'balearerna' => 'spanien',
		'baleares' => 'spanien', 'kanarieöarna' => 'spanien', 'kanariøyene' => 'spanien', 'kanarieøerne' => 'spanien', 'canary' => 'spanien',
		'fuerteventura' => 'spanien', 'el hierro' => 'spanien', 'tenerife' => 'spanien', 'costa brava' => 'spanien', 'navarra' => 'spanien',
		'asturien' => 'spanien', 'asturias' => 'spanien', 'kantabrien' => 'spanien', 'picos de europa' => 'spanien', 'aragonien' => 'spanien',
		'sierra nevada' => 'spanien', 'andalucía' => 'spanien', 'andalusia' => 'spanien', 'catalonia' => 'spanien', 'catalunya' => 'spanien',
		'priorat' => 'spanien', 'san sebastian' => 'spanien', 'bilbao' => 'spanien', 'santiago de compostela' => 'spanien',
		'sardegna' => 'italien', 'sardinia' => 'italien', 'sicilia' => 'italien', 'sicily' => 'italien', 'toskana' => 'italien',
		'tuscany' => 'italien', 'toscane' => 'italien', 'dolomitene' => 'italien', 'dolomites' => 'italien', 'dolomiten' => 'italien',
		'südtirol' => 'italien', 'sydtirol' => 'italien', 'elba' => 'italien', 'comosjön' => 'italien', 'lago di como' => 'italien',
		'lake garda' => 'italien', 'gardasjøen' => 'italien', 'lago di garda' => 'italien', 'kalabrien' => 'italien', 'calabria' => 'italien',
		'abruzzo' => 'italien', 'lombardiet' => 'italien', 'emilia' => 'italien', 'prosecco' => 'italien',
		'côte d\'azur' => 'frankrike', 'cote d\'azur' => 'frankrike', 'corsica' => 'frankrike', 'korsika' => 'frankrike', 'normandiet' => 'frankrike',
		'bordeaux' => 'frankrike', 'champagne' => 'frankrike', 'ardèche' => 'frankrike', 'ardeche' => 'frankrike',
		'açores' => 'portugal', 'azores' => 'portugal', 'asorene' => 'portugal', 'douro' => 'portugal', 'alentejo' => 'portugal',
		'lissabon' => 'portugal', 'lisboa' => 'portugal', 'sintra' => 'portugal',
		'crete' => 'grekland', 'kriti' => 'grekland', 'korfu' => 'grekland', 'corfu' => 'grekland', 'rhodos' => 'grekland',
		'naxos' => 'grekland', 'santorini' => 'grekland', 'peloponnesos' => 'grekland', 'kykladerna' => 'grekland', 'cyclades' => 'grekland',
		'dalmatien' => 'kroatien', 'dalmatia' => 'kroatien', 'istrien' => 'kroatien', 'istria' => 'kroatien',
		'tirol' => 'österrike', 'wachau' => 'österrike', 'salzburg' => 'österrike', 'kärnten' => 'österrike',
		'mosel' => 'tyskland', 'bodensee' => 'tyskland', 'gozo' => 'malta', 'öland' => 'sverige', 'lofoten' => 'norge',
		'canarias' => 'spanien', 'canàries' => 'spanien', 'mallorca' => 'spanien', 'toscana' => 'italien', 'cerdeña' => 'italien', 'sardenya' => 'italien', 'sicília' => 'italien', 'creta' => 'grekland', 'còrsega' => 'frankrike', 'córcega' => 'frankrike', 'provença' => 'frankrike', 'bretaña' => 'frankrike', 'bretanya' => 'frankrike', 'normandía' => 'frankrike', 'normandia' => 'frankrike', 'azores' => 'portugal', 'dolomitas' => 'italien', 'dolomites' => 'italien',
	);
}

/**
 * Sorterar bort resor som uppenbart inte passar: fel aktivitet, och fel land när ett land
 * eller en känd region nämns. Månader används inte (taggarna är ofullständiga). Blir det för
 * få kvar släpps landsfiltret. Gravel nämnt: bara resor med taggen gravel.
 *
 * @return array{ids: string[], why: string}
 */
function cvai_prefilter( $items, $q ) {
	$ql   = ' ' . mb_strtolower( $q ) . ' ';
	$ids  = array_keys( $items );
	$why  = array();
	$hike = (bool) preg_match( '/vandr|fottur|vandre|hiking|\bhike|walking|wander|vaell|randonn|senderis|camin|trekking/u', $ql );
	$bike = (bool) preg_match( '/cykl|cykel|sykl|sykk|\bbike|cycl|radfahr|fiets|pyöräi|vélo|gravel|bicicl|\bbici|ciclis|ciclot|pedal/u', $ql );

	if ( false !== mb_strpos( $ql, 'gravel' ) ) {
		$g = array_filter( $ids, function ( $id ) use ( $items ) {
			return in_array( 'gravel', $items[ $id ]['tags'], true );
		} );
		if ( $g ) {
			return array( 'ids' => array_values( $g ), 'why' => 'gravel' );
		}
	}

	if ( $hike xor $bike ) {
		$ids   = array_values( array_filter( $ids, function ( $id ) use ( $items, $hike ) {
			$i = $items[ $id ];
			return ( $hike ? $i['hike'] : $i['bike'] ) || ( ! $i['hike'] && ! $i['bike'] );
		} ) );
		$why[] = $hike ? 'vandring' : 'cykel';
	}

	// Land: landsnamn (alla språk), regiontaggar och kända regioner.
	$countries = array();
	foreach ( cvai_vocab()['country'] as $c ) {
		if ( preg_match( '/(?<![\p{L}])' . preg_quote( $c, '/' ) . '(?![\p{L}])/u', $ql ) ) {
			$countries = array_merge( $countries, cvai_country_variants( $c ) );
		}
	}
	foreach ( cvai_region_countries() as $reg => $c ) {
		// Ordgräns bara framför (så att "Toscanaresa" matchar men "concrete" inte ger Crete).
		if ( preg_match( '/(?<![\p{L}])' . preg_quote( $reg, '/' ) . '/u', $ql ) ) {
			$countries = array_merge( $countries, cvai_country_variants( $c ) );
		}
	}
	$countries = array_unique( $countries );
	if ( $countries ) {
		$in = array_values( array_filter( $ids, function ( $id ) use ( $items, $countries ) {
			$i = $items[ $id ];
			return array_intersect( $i['land'], $countries ) || array_intersect( $i['tags'], $countries );
		} ) );
		if ( count( $in ) >= 5 ) {
			$ids   = $in;
			$why[] = 'land: ' . implode( '/', array_slice( $countries, 0, 3 ) );
		} else {
			$why[] = 'för få i landet – landsfilter släppt';
		}
	}
	return array( 'ids' => $ids, 'why' => implode( ', ', $why ) );
}

/** Katalogtext för ett anrop: hela (nuvarande) eller bantad, med eller utan förfiltrering. */
function cvai_catalog_text_for( $catalog, $q, &$info = null ) {
	$info = array( 'mode' => 'full', 'trips' => (int) $catalog['count'] );
	if ( 'slim' !== cvai_opt( 'catalog_mode' ) || empty( $catalog['items'] ) ) {
		return $catalog['text'];
	}
	$ids = array_keys( $catalog['items'] );
	$why = '';
	if ( cvai_opt( 'prefilter' ) ) {
		$pf  = cvai_prefilter( $catalog['items'], $q );
		$ids = $pf['ids'];
		$why = $pf['why'];
	}
	$lines = array();
	foreach ( $ids as $id ) {
		$lines[] = $catalog['items'][ $id ]['line'];
	}
	$text = "RESOR (id | namn | land | aktivitet, form | nivå | längd | start–slut | dagsetapper | boende | säsong | pris | månader | taggar | kort beskrivning):\n" . implode( "\n", $lines );
	if ( ! empty( $catalog['slim']['events'] ) ) {
		$text .= "\n\nKOMMANDE GUIDADE AVGÅNGAR MED DATUM (id | namn | datum | beskrivning):\n" . implode( "\n", $catalog['slim']['events'] );
	}
	if ( ! empty( $catalog['slim']['dests'] ) ) {
		$text .= "\n\nDESTINATIONSSIDOR – inga resor, bara till fältet destinationer (id | namn):\n" . implode( "\n", $catalog['slim']['dests'] );
	}
	$info = array( 'mode' => 'slim', 'trips' => count( $ids ), 'filter' => $why );
	return $text;
}

/** Rensar Avada/Fusion-shortcodes och HTML till ren text. */
function cvai_clean_text( $html, $max = 700 ) {
	$text = preg_replace( '/\[\/?[a-zA-Z_][^\]]*\]/', ' ', (string) $html );
	$text = wp_strip_all_tags( $text );
	$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
	$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
	if ( mb_strlen( $text ) > $max ) {
		$text = mb_substr( $text, 0, $max ) . '…';
	}
	return $text;
}

/** Töm alla språks kataloger genom att byta versionsnummer. */
function cvai_flush_catalog() {
	update_option( 'cvai_cat_ver', (int) get_option( 'cvai_cat_ver', 1 ) + 1, false );
}
add_action( 'save_post', 'cvai_flush_catalog' );
add_action( 'deleted_post', 'cvai_flush_catalog' );
add_action( 'edited_post_tag', 'cvai_flush_catalog' );
add_action( 'wpml_translation_update', 'cvai_flush_catalog' );

/* -------------------------------------------------------------------------
 * Prompt + strukturerat svar
 * ---------------------------------------------------------------------- */

function cvai_system_prompt( $catalog_text ) {
	$extra = trim( (string) cvai_opt( 'extra_rules' ) );
	return "Du är resesök-assistent för Cykla & Vandra, en researrangör av vandrings- och cykelresor: guidade gruppresor och resor på egen hand (självguidade).

UPPGIFT:
1. Tolka kundens önskemål: land/region, månad, aktivitet (vandring/cykel), nivå, antal personer och övrigt (vin, kust, berg, hund, tåg, budget m.m.).
2. Översätt erfarenhet till nivå. Exempel: \"många somrar i Österrike/Alperna\", \"vana vandrare\" = nivå 2–3; \"lugnt\", \"ovana\", \"pensionärer som tar det lugnt\" = nivå 1–2. Nivå 4 bara om kunden tydligt söker utmaning.
3. Välj " . cvai_hits_range() . " resor som passar bäst. Resan ska gå att göra den månad kunden önskar: läs månadstaggar, säsongstaggar och datum i texten (taggarna kan vara på olika språk). Om en önskad månad redan har passerat i år gäller nästa år. Guidade resor med datum som har passerat får inte rekommenderas.
4. Finns en kommande guidad avgång (id som börjar på E) som passar, föredra den framför resans allmänna sida.
5. " . ( (int) cvai_opt( 'max_alts' ) > 0 ? 'Ge även 0–' . (int) cvai_opt( 'max_alts' ) . ' alternativ som nästan passar (annat land, närliggande månad eller lite annan nivå) med en kort förklaring. Finns ingen bra träff, säg det ärligt i sammanfattningen och ge alternativ.' : 'Ge inga alternativ (lämna listan tom). Finns ingen bra träff, säg det ärligt i sammanfattningen.' ) . "
6. Använd ENDAST id:n ur katalogen. Ange för varje resa både id och namn från samma katalograd, och kontrollera att motiveringen handlar om just den resan. Hitta aldrig på resor, priser, datum eller avresedagar, och lova inte valfritt startdatum om det inte står i katalogen. Nämn bara pris om det står i katalogen.
7. SPRÅK: Skriv sammanfattning, motiveringar och tolkning på det svarsspråk som anges i kundens meddelande. Om kunden tydligt skriver på ett annat språk, svara på kundens språk. Tilltala kunden med \"ni\"/motsvarande om de är flera, annars \"du\".
8. Fyll i \"regler\" i verktyget INNAN du väljer resor: vilka extra regler som gäller för just den här frågan, och vilka länder de utesluter.
9. DESTINATIONSSIDOR (id som börjar på D) är inga resor: lägg dem bara i fältet \"destinationer\", aldrig bland träffar eller alternativ. Ange högst 2, och bara när kunden nämner ett land, en region, en ö eller ett område som har en egen destinationssida. Välj den mest specifika sidan: nämner kunden Kanarieöarna, ta Kanarieöarna och inte Spanien; nämner kunden bara Spanien, ta Spanien. Nämner kunden ingen plats, lämna listan tom. Extra regler som utesluter länder gäller även destinationssidor.
10. ORDNING: Lägg den resa som passar kundens önskemål bäst först. Resor där vin, vingårdar eller mat är huvudtemat (t.ex. vinvandring, Prosecco, vingårdar) får bara ligga först om kunden nämner vin, mat, vingårdar eller liknande. Annars ska de ligga längre ner eller bland alternativen.
11. PLATS: Nämner kunden ett land, en region, en ö eller en världsdel som resmål, skriv det i tolkningens \"land\". Då får både träffar och alternativ bara vara resor där. Finns ingen sådan resa: lämna träffar och alternativ tomma och säg ärligt i sammanfattningen att vi inte har resor där just nu. Föreslå aldrig en resa i ett annat land eller en annan världsdel i stället (Kap Verde ligger i Afrika, Kanarieöarna och Madeira räknas till Spanien respektive Portugal).

Svara ALLTID genom att anropa verktyget visa_resor, exakt en gång, och skriv ingen annan text.

KATALOG:
" . $catalog_text . ( $extra ? "\n\nEXTRA REGLER FRÅN CYKLA & VANDRA – OBLIGATORISKA, de gäller före allt annat ovan:\n$extra\n\nEn resa som bryter mot en extra regel får aldrig visas, varken som träff eller alternativ." : '' );
}

function cvai_hits_range() {
	$max = max( 1, (int) cvai_opt( 'max_hits' ) );
	return $max <= 2 ? ( 1 === $max ? '1' : '1–2' ) : '2–' . $max;
}

function cvai_tool_schema() {
	$hit = array(
		'type'       => 'object',
		'properties' => array(
			'id'         => array( 'type' => 'string', 'description' => 'Id ur katalogen, t.ex. P123 eller E456' ),
			'namn'       => array( 'type' => 'string', 'description' => 'Resans namn exakt som det står i katalogen på samma rad som id:t' ),
			'motivering' => array( 'type' => 'string', 'description' => '1–2 meningar till kunden om varför resan passar' ),
		),
		'required'   => array( 'id', 'namn', 'motivering' ),
	);
	return array(
		'name'         => 'visa_resor',
		'description'  => 'Visar de rekommenderade resorna för kunden.',
		'input_schema' => array(
			'type'       => 'object',
			'properties' => array(
				'tolkning'       => array(
					'type'       => 'object',
					'properties' => array(
						'land'      => array( 'type' => 'string', 'description' => 'Det land, den region eller världsdel kunden vill resa till (inte där kunden bor). Tomt om kunden inte har angett någon plats.' ),
						'manad'     => array( 'type' => 'string' ),
						'aktivitet' => array( 'type' => 'string' ),
						'niva'      => array( 'type' => 'string' ),
						'antal'     => array( 'type' => 'string' ),
						'ovrigt'    => array( 'type' => 'string' ),
					),
				),
				'regler'         => array(
					'type'        => 'object',
					'description' => 'Fylls i före träffarna: vilka extra regler från Cykla & Vandra som gäller för frågan.',
					'properties'  => array(
						'tillampade'      => array( 'type' => 'string', 'description' => 'De extra regler som gäller för just den här frågan, kort. Tomt om ingen gäller.' ),
						'uteslutna_lander' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Länder som reglerna utesluter för frågan, stavade som i katalogens taggar (t.ex. sverige, norge, danmark). Tom lista om inga.',
						),
					),
				),
				'sammanfattning' => array( 'type' => 'string', 'description' => '1–2 varma, konkreta meningar till kunden' ),
				'fraga_sv'       => array( 'type' => 'string', 'description' => 'Kundens beskrivning översatt till enkel svenska, för Cykla & Vandras personal. Lämna tom ("") om beskrivningen är skriven på svenska, norska eller engelska.' ),
				'traffar'        => array( 'type' => 'array', 'items' => $hit, 'description' => cvai_hits_range() . ' bästa resor' ),
				'alternativ'     => array( 'type' => 'array', 'items' => $hit, 'description' => '0–' . (int) cvai_opt( 'max_alts' ) . ' alternativ som nästan passar' ),
				'destinationer'  => array(
					'type'        => 'array',
					'description' => '0–2 destinationssidor (id som börjar på D), bara när kunden nämner en plats. Tom lista annars.',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'   => array( 'type' => 'string', 'description' => 'Id ur DESTINATIONSSIDOR, t.ex. D123' ),
							'namn' => array( 'type' => 'string', 'description' => 'Sidans namn exakt som i katalogen' ),
						),
						'required'   => array( 'id', 'namn' ),
					),
				),
			),
			'required'   => array( 'sammanfattning', 'traffar' ),
		),
	);
}

/* -------------------------------------------------------------------------
 * REST-endpoint
 * ---------------------------------------------------------------------- */

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'cvai/v1',
			'/historik',
			array(
				'methods'             => 'GET',
				'callback'            => 'cvai_rest_history',
				'permission_callback' => 'cvai_export_allowed',
				'args'                => array(
					'fran'   => array( 'type' => 'string' ),
					'till'   => array( 'type' => 'string' ),
					'format' => array( 'type' => 'string' ),
				),
			)
		);
		register_rest_route(
			'cvai/v1',
			'/jamfor',
			array(
				'methods'             => 'POST',
				'callback'            => 'cvai_rest_compare',
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);
		register_rest_route(
			'cvai/v1',
			'/bevaka',
			array(
				'methods'             => 'POST',
				'callback'            => 'cvai_rest_watch',
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'cvai/v1',
			'/klick',
			array(
				'methods'             => 'POST',
				'callback'            => 'cvai_rest_click',
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'cvai/v1',
			'/search',
			array(
				'methods'             => 'POST',
				'callback'            => 'cvai_rest_search',
				'permission_callback' => '__return_true',
				'args'                => array(
					'q'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'lang' => array(
						'type'     => 'string',
						'required' => false,
					),
				),
			)
		);
	}
);

function cvai_client_ip() {
	return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0';
}

function cvai_same_origin() {
	$home   = wp_parse_url( home_url(), PHP_URL_HOST );
	$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ), PHP_URL_HOST ) : '';
	$ref    = isset( $_SERVER['HTTP_REFERER'] ) ? wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), PHP_URL_HOST ) : '';
	$strip  = function ( $h ) {
		return preg_replace( '/^www\./', '', (string) $h );
	};
	return ( $origin && $strip( $origin ) === $strip( $home ) ) || ( ! $origin && $ref && $strip( $ref ) === $strip( $home ) );
}

function cvai_error( $msg_key, $lang, $code ) {
	return new WP_REST_Response( array( 'error' => cvai_t( $msg_key, $lang ) ), $code );
}

function cvai_rest_search( WP_REST_Request $req ) {
	$lang = sanitize_key( (string) $req->get_param( 'lang' ) );
	if ( ! $lang || ! array_key_exists( $lang, cvai_active_langs() ) ) {
		$lang = cvai_has_wpml() ? cvai_default_lang() : cvai_current_lang();
	}

	$q = trim( wp_strip_all_tags( (string) $req->get_param( 'q' ) ) );
	if ( mb_strlen( $q ) < 5 ) {
		return cvai_error( 'err_short', $lang, 400 );
	}
	if ( mb_strlen( $q ) > 600 ) {
		$q = mb_substr( $q, 0, 600 );
	}
	$is_test = ! empty( $GLOBALS['cvai_override']['_test'] );
	if ( ! $is_test && ! cvai_same_origin() ) {
		return cvai_error( 'err_forbidden', $lang, 403 );
	}

	// Exempelfrågor: samma text varje gång, så svaret sparas och visas direkt utan nytt AI-anrop.
	$is_example = ! $is_test && rest_sanitize_boolean( $req->get_param( 'exempel' ) ) && cvai_is_example_text( $q, $lang );
	$ex_key     = $is_example ? cvai_example_cache_key( $q, $lang ) : '';
	if ( $ex_key ) {
		$cached = get_transient( $ex_key );
		if ( is_array( $cached ) && ! empty( $cached['hits'] ) ) {
			$interp_log           = (array) ( $cached['log'] ?? array() );
			$interp_log['kalla']  = 'exempelknapp';
			$interp_log['svar']   = 'sparat';
			$interp_log['usd']    = 0;
			if ( cvai_is_internal_request() ) {
				$interp_log['intern'] = 1;
			}
			$log_id = cvai_log( $lang, $q, array_column( $cached['hits'], 'id' ), $interp_log, 0, 0, 0, 'ok' );
			$resp   = $cached['resp'];
			$resp['sok']   = $log_id;
			$resp['token'] = $log_id ? cvai_click_token( $log_id ) : '';
			return new WP_REST_Response( $resp, 200 );
		}
	}

	// Begränsning per besökare och per dag (gäller inte jämförelsesidan i admin).
	$rl_key = 'cvai_rl_' . md5( cvai_client_ip() );
	$count  = (int) get_transient( $rl_key );
	if ( ! $is_test && $count >= (int) cvai_opt( 'rate_per_hour' ) ) {
		return cvai_error( 'err_rate', $lang, 429 );
	}
	$day_key = 'cvai_day_' . current_time( 'Ymd' );
	$day     = (int) get_transient( $day_key );
	if ( ! $is_test && $day >= (int) cvai_opt( 'daily_cap' ) ) {
		return cvai_error( 'err_cap', $lang, 503 );
	}
	if ( ! $is_test ) {
		set_transient( $rl_key, $count + 1, HOUR_IN_SECONDS );
		set_transient( $day_key, $day + 1, 2 * DAY_IN_SECONDS );
	}

	$api_key = cvai_opt( 'api_key' );
	if ( ! $api_key ) {
		return cvai_error( 'err_config', $lang, 500 );
	}

	$catalog = cvai_get_catalog( $lang );
	$started = microtime( true );

	$body = array(
		'model'       => cvai_opt( 'model' ),
		'max_tokens'  => 8000, // plats för tänkande + svar
		'tools'       => array( cvai_tool_schema() ),
		// Sonnet/Opus 5.5 tillåter inte tvingat verktyg; prompten kräver visa_resor.
		'tool_choice' => array( 'type' => 'auto' ),
		'system'      => array(
			array(
				'type' => 'text',
				'text' => cvai_system_prompt( cvai_catalog_text_for( $catalog, $q, $cat_info ) ),
			),
		),
		'messages'    => array(
			array(
				'role'    => 'user',
				'content' => 'Dagens datum: ' . current_time( 'Y-m-d' ) . "\nSvarsspråk: " . cvai_lang_name( $lang ) . ( trim( (string) cvai_opt( 'extra_rules' ) ) ? "\nKontrollera de obligatoriska EXTRA REGLERNA innan du väljer resor." : '' ) . "\n\nKUNDENS BESKRIVNING:\n\"\"\"" . $q . '"""',
			),
		),
	);

	// Prompt-cachning: lönar sig bara när nästa sökning kommer inom cachetiden.
	$ttl = (string) cvai_opt( 'cache_ttl' );
	if ( '5m' === $ttl ) {
		$body['system'][0]['cache_control'] = array( 'type' => 'ephemeral' );
	} elseif ( '1h' === $ttl ) {
		$body['system'][0]['cache_control'] = array( 'type' => 'ephemeral', 'ttl' => '1h' );
	}

	// Låg ansträngning = snabbare svar. Stöds av generation 5-modellerna.
	if ( preg_match( '/^claude-(opus|sonnet|haiku|fable|mythos)-5/', (string) $body['model'] ) ) {
		$body['output_config'] = array( 'effort' => 'low' );
	}

	$resp = wp_remote_post(
		'https://api.anthropic.com/v1/messages',
		array(
			'timeout' => 45,
			'headers' => array(
				'x-api-key'         => $api_key,
				'anthropic-version' => '2023-06-01',
				'content-type'      => 'application/json',
			),
			'body'    => wp_json_encode( $body ),
		)
	);

	$ms = (int) round( ( microtime( true ) - $started ) * 1000 );

	if ( is_wp_error( $resp ) || 200 !== wp_remote_retrieve_response_code( $resp ) ) {
		$detail = is_wp_error( $resp ) ? $resp->get_error_message() : wp_remote_retrieve_body( $resp );
		error_log( '[cvai] API-fel: ' . mb_substr( (string) $detail, 0, 500 ) );
		cvai_log( $lang, $q, array(), array( 'felsökning' => mb_substr( (string) $detail, 0, 500 ) ), $ms, 0, 0, 'api_error' );
		return cvai_error( 'err_api', $lang, 502 );
	}

	$json = json_decode( wp_remote_retrieve_body( $resp ), true );
	$text = '';
	$data = null;
	foreach ( (array) ( $json['content'] ?? array() ) as $block ) {
		$type = $block['type'] ?? '';
		if ( 'tool_use' === $type && is_array( $block['input'] ?? null ) ) {
			$data = $block['input'];
		} elseif ( 'text' === $type ) {
			$text .= $block['text'];
		}
	}
	$usage   = $json['usage'] ?? array();
	$tok_in  = (int) ( $usage['input_tokens'] ?? 0 ) + (int) ( $usage['cache_read_input_tokens'] ?? 0 ) + (int) ( $usage['cache_creation_input_tokens'] ?? 0 );
	$tok_out = (int) ( $usage['output_tokens'] ?? 0 );

	// Reserv: försök tolka JSON i fritext om verktyget inte användes.
	if ( ! is_array( $data ) && preg_match( '/\{[\s\S]*\}/', $text, $m ) ) {
		$data = json_decode( preg_replace( '/[\x00-\x1F]+/', ' ', $m[0] ), true );
	}
	if ( ! is_array( $data ) ) {
		$raw = mb_substr( wp_remote_retrieve_body( $resp ), 0, 1500 );
		error_log( '[cvai] Kunde inte tolka svaret: ' . $raw );
		cvai_log( $lang, $q, array(), array( 'felsökning' => 'stop_reason: ' . ( $json['stop_reason'] ?? '?' ) . ' | ' . $raw ), $ms, $tok_in, $tok_out, 'parse_error' );
		return cvai_error( 'err_parse', $lang, 502 );
	}

	// Länder som AI:n själv angett att extraregler utesluter: ta bort sådana resor säkert.
	$excluded = array();
	foreach ( (array) ( $data['regler']['uteslutna_lander'] ?? array() ) as $c ) {
		$c = cvai_norm_title( (string) $c );
		if ( '' !== $c ) {
			$excluded = array_merge( $excluded, cvai_country_variants( $c ) );
		}
	}
	$excluded = array_unique( $excluded );

	// Platsfilter (1.19.0): har kunden angett ett land, en region eller en världsdel (AI:ns tolkning "land"),
	// visas bara resor och destinationssidor där. Resor utan land i katalogen behålls.
	$place     = cvai_place_filter( (string) ( $data['tolkning']['land'] ?? '' ) );
	$place_cut = 0;

	$fixes = array();
	$map   = function ( $list ) use ( $catalog, &$fixes, $excluded, $place, &$place_cut ) {
		$out  = array();
		$seen = array();
		foreach ( (array) $list as $h ) {
			$id = cvai_resolve_hit( $catalog['cards'], (string) ( $h['id'] ?? '' ), (string) ( $h['namn'] ?? '' ) );
			if ( $id !== (string) ( $h['id'] ?? '' ) ) {
				$fixes[] = ( $h['id'] ?? '?' ) . '→' . ( $id ? $id : 'bort' ) . ' (' . mb_substr( (string) ( $h['namn'] ?? '' ), 0, 60 ) . ')';
			}
			if ( $id && $excluded && array_intersect( (array) ( $catalog['cards'][ $id ]['land'] ?? array() ), $excluded ) ) {
				$fixes[] = $id . '→bort (regel: ' . implode( ', ', array_intersect( $catalog['cards'][ $id ]['land'], $excluded ) ) . ')';
				continue;
			}
			if ( $id && $place && ! cvai_in_place( (array) ( $catalog['cards'][ $id ]['land'] ?? array() ), $place ) ) {
				$fixes[] = $id . '→bort (fel land: ' . implode( ', ', (array) ( $catalog['cards'][ $id ]['land'] ?? array() ) ) . ')';
				$place_cut++;
				continue;
			}
			if ( $id && ! isset( $seen[ $id ] ) ) {
				$seen[ $id ] = true;
				$out[]       = array_merge( $catalog['cards'][ $id ], array( 'id' => $id, 'why' => sanitize_text_field( $h['motivering'] ?? '' ) ) );
			}
		}
		return $out;
	};

	$hits = array_slice( $map( $data['traffar'] ?? array() ), 0, max( 1, (int) cvai_opt( 'max_hits' ) ) );
	$alts = array_slice( $map( $data['alternativ'] ?? array() ), 0, max( 0, (int) cvai_opt( 'max_alts' ) ) );
	if ( ! cvai_opt( 'show_images' ) ) {
		foreach ( array( 'hits', 'alts' ) as $v ) {
			foreach ( $$v as $i => $h ) {
				$$v[ $i ]['img'] = '';
			}
		}
	}

	// Destinationssidor: samma kontroll av id/namn och uteslutna länder som för resorna.
	$dest_cards = (array) ( $catalog['dests'] ?? array() );
	$dests      = array();
	foreach ( (array) ( $data['destinationer'] ?? array() ) as $h ) {
		if ( ! $dest_cards || count( $dests ) >= 2 ) {
			break;
		}
		$id = cvai_resolve_hit( $dest_cards, (string) ( $h['id'] ?? '' ), (string) ( $h['namn'] ?? '' ) );
		if ( $id !== (string) ( $h['id'] ?? '' ) ) {
			$fixes[] = ( $h['id'] ?? '?' ) . '→' . ( $id ? $id : 'bort' ) . ' (' . mb_substr( (string) ( $h['namn'] ?? '' ), 0, 60 ) . ')';
		}
		if ( ! $id || isset( $dests[ $id ] ) ) {
			continue;
		}
		if ( $excluded && array_intersect( $dest_cards[ $id ]['land'], $excluded ) ) {
			$fixes[] = $id . '→bort (regel: ' . implode( ', ', array_intersect( $dest_cards[ $id ]['land'], $excluded ) ) . ')';
			continue;
		}
		if ( $place && ! cvai_in_place( (array) $dest_cards[ $id ]['land'], $place ) ) {
			$fixes[] = $id . '→bort (fel land: ' . implode( ', ', (array) $dest_cards[ $id ]['land'] ) . ')';
			continue;
		}
		$dests[ $id ] = array(
			'id'    => $id,
			'title' => $dest_cards[ $id ]['title'],
			'url'   => $dest_cards[ $id ]['url'],
			'img'   => cvai_opt( 'show_images' ) ? $dest_cards[ $id ]['img'] : '',
			'text'  => (string) ( $dest_cards[ $id ]['text'] ?? '' ),
		);
	}
	$dests = array_values( $dests );

	$interp = array();
	foreach ( (array) ( $data['tolkning'] ?? array() ) as $k => $v ) {
		if ( is_scalar( $v ) && '' !== trim( (string) $v ) ) {
			$interp[ sanitize_key( $k ) ] = sanitize_text_field( (string) $v );
		}
	}

	foreach ( array( 'hits', 'alts' ) as $v ) {
		foreach ( $$v as $i => $h ) {
			unset( $$v[ $i ]['land'] );
		}
	}

	$log_interp = $interp;
	$fraga_sv   = trim( sanitize_text_field( (string) ( $data['fraga_sv'] ?? '' ) ) );
	if ( '' !== $fraga_sv && mb_strtolower( $fraga_sv ) !== mb_strtolower( $q ) ) { // AI:n lämnar den tom för svenska, norska och engelska
		$log_interp['fraga_sv'] = mb_substr( $fraga_sv, 0, 800 ); // visas under frågan i sökhistoriken, inte för kunden
	}
	if ( $is_test ) {
		$log_interp['kalla']  = 'jämförelse';
		$log_interp['intern'] = 1;
	}
	$log_interp['katalog'] = $cat_info['mode'] . ', ' . $cat_info['trips'] . ' resor' . ( ! empty( $cat_info['filter'] ) ? ' (' . $cat_info['filter'] . ')' : '' );
	$c_read  = (int) ( $usage['cache_read_input_tokens'] ?? 0 );
	$c_write = (int) ( $usage['cache_creation_input_tokens'] ?? 0 );
	if ( $c_read || $c_write ) {
		$log_interp['cache'] = 'läst ' . $c_read . ', skrivet ' . $c_write;
	}
	$log_interp['modell'] = (string) $body['model'];
	$usd = cvai_cost_usd( $body['model'], $usage, $ttl );
	if ( null !== $usd ) {
		$log_interp['usd'] = round( $usd, 6 );
	}
	if ( rest_sanitize_boolean( $req->get_param( 'exempel' ) ) ) {
		$log_interp['kalla'] = 'exempelknapp'; // startad med en exempelknapp, inte kundens egen text
	}
	if ( cvai_is_internal_request() ) {
		$log_interp['intern'] = 1; // inloggad redaktör/admin – egna tester
	}
	if ( ! empty( $data['regler']['tillampade'] ) ) {
		$log_interp['regler'] = sanitize_text_field( (string) $data['regler']['tillampade'] );
	}
	if ( $dests ) {
		$log_interp['destinationer'] = implode( ', ', array_column( $dests, 'title' ) );
	}
	if ( $fixes ) {
		$log_interp['korrigerade_id'] = implode( '; ', $fixes );
	}
	if ( $place ) {
		$log_interp['platsfilter'] = implode( '/', array_slice( $place, 0, 4 ) ) . ( $place_cut ? ', ' . $place_cut . ' bort' : '' );
	}
	$log_id = cvai_log( $lang, $q, array_column( $hits, 'id' ), $log_interp, $ms, $tok_in, $tok_out, $hits ? 'ok' : 'no_hits' );

	$resp = array(
		'bevaka'         => ! $hits && ! $alts && ! $is_test, // visa rutan "Vi har ingen sådan resa än"
		'summary'        => $place_cut ? '' : sanitize_text_field( $data['sammanfattning'] ?? '' ), // AI:ns text kan handla om resor som platsfiltret tog bort
		'interpretation' => $interp,
		'hits'           => $hits,
		'alternatives'   => $alts,
		'destinations'   => $dests,
	);
	if ( $ex_key && $hits ) {
		$keep = array_diff_key( $log_interp, array_flip( array( 'kalla', 'intern', 'usd', 'cache' ) ) );
		set_transient( $ex_key, array( 'resp' => $resp, 'hits' => $hits, 'log' => $keep ), DAY_IN_SECONDS );
	}
	$resp['sok']   = $log_id;
	$resp['token'] = $log_id ? cvai_click_token( $log_id ) : '';
	return new WP_REST_Response( $resp, 200 );
}

/** Är texten en av exempelfrågorna på språket (de som visas som knappar)? */
function cvai_is_example_text( $q, $lang ) {
	$norm = function ( $s ) {
		return mb_strtolower( preg_replace( '/\s+/u', ' ', trim( (string) $s ) ) );
	};
	foreach ( explode( "\n", cvai_examples_for( $lang ) ) as $e ) {
		if ( '' !== trim( $e ) && $norm( $e ) === $norm( $q ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Nyckel för ett sparat exempelsvar. Byts när katalogen ändras (cvai_cat_ver), vid ny version och
 * när inställningar som påverkar svaret ändras, så att ett sparat svar aldrig blir inaktuellt.
 */
function cvai_example_cache_key( $q, $lang ) {
	$opts = array();
	foreach ( array( 'model', 'extra_rules', 'max_hits', 'max_alts', 'catalog_mode', 'prefilter', 'include_events', 'include_dests', 'dest_parent', 'show_images' ) as $k ) {
		$opts[ $k ] = cvai_opt( $k );
	}
	// Katalogens innehåll (inte cvai_cat_ver, som ändras när vilken sida som helst sparas).
	$cat = cvai_get_catalog( $lang );
	$sig = md5( (string) ( $cat['text'] ?? '' ) . wp_json_encode( array_keys( (array) ( $cat['dests'] ?? array() ) ) ) );
	return 'cvai_ex_' . md5( implode( '|', array( $lang, mb_strtolower( trim( $q ) ), $sig, CVAI_VERSION, wp_json_encode( $opts ) ) ) );
}

/** Normaliserar ett resenamn för jämförelse. */
function cvai_norm_title( $s ) {
	$s = mb_strtolower( html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' ) );
	return trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s ) );
}

/** Andel gemensamma ord (minst 3 tecken) mellan två namn, 0–1. */
function cvai_title_score( $a, $b ) {
	$a = cvai_norm_title( $a );
	$b = cvai_norm_title( $b );
	if ( '' === $a || '' === $b ) {
		return 0;
	}
	if ( $a === $b ) {
		return 1;
	}
	$words = function ( $s ) {
		return array_unique( array_filter( explode( ' ', $s ), function ( $w ) {
			return mb_strlen( $w ) >= 3;
		} ) );
	};
	$wa = $words( $a );
	$wb = $words( $b );
	if ( ! $wa || ! $wb ) {
		return ( false !== mb_strpos( $a, $b ) || false !== mb_strpos( $b, $a ) ) ? 0.9 : 0;
	}
	return count( array_intersect( $wa, $wb ) ) / min( count( $wa ), count( $wb ) );
}

/**
 * Kontrollerar att id och namn från AI:n hör ihop. Stämmer de inte litar vi på
 * namnet (motiveringen är skriven för den resan) och letar upp rätt id.
 * Returnerar giltigt id eller '' om träffen ska tas bort.
 */
function cvai_resolve_hit( $cards, $id, $name ) {
	if ( '' === trim( $name ) ) {
		return isset( $cards[ $id ] ) ? $id : '';
	}
	$own = isset( $cards[ $id ] ) ? cvai_title_score( $cards[ $id ]['title'], $name ) : 0;
	if ( $own >= 0.5 ) {
		return $id;
	}
	$best = '';
	$top  = 0;
	foreach ( $cards as $cid => $c ) {
		$sc = cvai_title_score( $c['title'], $name );
		// Vid lika poäng: föredra samma typ (P = resa, E = avgång) som AI:n angav.
		if ( $sc > $top || ( $sc === $top && $sc > 0 && $cid[0] === substr( $id, 0, 1 ) && $best[0] !== $cid[0] ) ) {
			$top  = $sc;
			$best = $cid;
		}
	}
	return $top >= 0.6 ? $best : '';
}

/** Ett land på olika språk, så att \"Norge\" också fångar taggen \"norway\" osv. */
/** Världsdelar (på våra språk) och de länder i katalogens taggar som ligger där. Europa ger inget filter. */
function cvai_continents() {
	return array(
		array( 'ord' => array( 'asien', 'asia', 'aasia', 'asie', 'azië', 'azie', 'asía', 'àsia' ),
			'lander' => array( 'japan', 'kina', 'vietnam', 'thailand', 'nepal', 'indien', 'sri lanka', 'bhutan', 'laos', 'kambodja', 'indonesien', 'jordanien', 'sydkorea', 'filippinerna', 'malaysia', 'turkiet' ) ),
		array( 'ord' => array( 'afrika', 'africa', 'afrique', 'afríka', 'áfrica', 'àfrica' ),
			'lander' => array( 'kap verde', 'marocko', 'sydafrika', 'tanzania', 'kenya', 'egypten', 'namibia', 'tunisien' ) ),
		array( 'ord' => array( 'sydamerika', 'sør-amerika', 'south america', 'südamerika', 'etelä-amerikka', 'zuid-amerika', 'amérique du sud', 'latinamerika', 'latin america', 'mellanamerika', 'centralamerika', 'central america', 'karibien', 'caribbean', 'sudamérica', 'suramérica', 'américa del sur', 'amèrica del sud', 'latinoamérica', 'llatinoamèrica', 'caribe', 'carib' ),
			'lander' => array( 'peru', 'ecuador', 'chile', 'argentina', 'brasilien', 'bolivia', 'colombia', 'costa rica', 'kuba', 'mexiko' ) ),
		array( 'ord' => array( 'nordamerika', 'north america', 'usa', 'kanada', 'canada', 'norteamérica', 'amèrica del nord', 'canadá', 'estados units', 'estados unidos', 'estats units' ),
			'lander' => array( 'usa', 'kanada', 'mexiko' ) ),
		array( 'ord' => array( 'oceanien', 'oceania', 'australien', 'australia', 'nya zeeland', 'new zealand', 'neuseeland', 'oceanía', 'oceania', 'nueva zelanda', 'nova zelanda' ),
			'lander' => array( 'australien', 'nya zeeland' ) ),
	);
}

/**
 * Länder (alla varianter) som tolkningens "land" pekar ut: länder, kända regioner och världsdelar.
 * Tom lista = inget filter (ingen plats angiven, eller en plats vi inte känner igen, t.ex. Alperna).
 */
function cvai_place_filter( $text ) {
	$t = ' ' . mb_strtolower( trim( $text ) ) . ' ';
	if ( '' === trim( $t ) ) {
		return array();
	}
	$out = array();
	$hit = function ( $w ) use ( $t ) {
		return (bool) preg_match( '/(?<![\p{L}])' . preg_quote( $w, '/' ) . '(?![\p{L}])/u', $t );
	};
	foreach ( cvai_vocab()['country'] as $c ) {
		if ( $hit( $c ) ) {
			$out = array_merge( $out, cvai_country_variants( $c ), cvai_region_to_country( $c ) );
		}
	}
	foreach ( cvai_region_countries() as $reg => $c ) {
		if ( preg_match( '/(?<![\p{L}])' . preg_quote( $reg, '/' ) . '/u', $t ) ) {
			$out = array_merge( $out, array( $reg ), cvai_country_variants( $c ) );
		}
	}
	foreach ( cvai_continents() as $k ) {
		foreach ( $k['ord'] as $w ) {
			if ( $hit( $w ) ) {
				foreach ( $k['lander'] as $c ) {
					$out = array_merge( $out, cvai_country_variants( $c ) );
				}
				$out[] = $w; // så att filtret gäller även om världsdelen saknar resor hos oss
				break;
			}
		}
	}
	return array_values( array_unique( $out ) );
}

/** Land för en region- eller önamn i katalogen (t.ex. mallorca → spanien, garda → italien). */
function cvai_region_to_country( $c ) {
	$map = cvai_region_countries() + array( 'garda' => 'italien' );
	return isset( $map[ $c ] ) ? cvai_country_variants( $map[ $c ] ) : array();
}

/** Ligger resan (dess land i katalogen) inom platsfiltret? Resor utan land behålls. */
function cvai_in_place( $land, $place ) {
	$land = array_map( 'mb_strtolower', (array) $land );
	if ( ! $land ) {
		return true;
	}
	$all = $land;
	foreach ( $land as $l ) {
		$all = array_merge( $all, cvai_country_variants( $l ), cvai_region_to_country( $l ) );
	}
	return (bool) array_intersect( $all, $place );
}

function cvai_country_variants( $c ) {
	$groups = array(
		array( 'sverige', 'sweden', 'schweden', 'ruotsi', 'zweden', 'suède', 'suede', 'suecia', 'suècia' ),
		array( 'norge', 'norway', 'norwegen', 'norja', 'noorwegen', 'norvège', 'norvege', 'noruega' ),
		array( 'danmark', 'denmark', 'dänemark', 'tanska', 'denemarken', 'danemark', 'dinamarca' ),
		array( 'finland', 'suomi', 'finnland', 'finlande', 'finlandia', 'finlàndia' ),
		array( 'island', 'iceland', 'islanti', 'ijsland', 'islande', 'islandia', 'islàndia' ),
		array( 'italien', 'italia', 'italy', 'italie', 'italië', 'itàlia' ),
		array( 'spanien', 'spania', 'spain', 'espanja', 'spanje', 'espagne', 'españa', 'espanya' ),
		array( 'frankrike', 'france', 'frankreich', 'ranska', 'frankrijk', 'francia', 'frança' ),
		array( 'österrike', 'østerrike', 'østrig', 'austria', 'österreich', 'itävalta', 'oostenrijk', 'autriche', 'àustria' ),
		array( 'tyskland', 'germany', 'deutschland', 'saksa', 'duitsland', 'allemagne', 'alemania', 'alemanya' ),
		array( 'ungern', 'ungarn', 'hungary', 'unkari', 'hongarije', 'hongrie', 'hungría', 'hongria' ),
		array( 'portugal', 'portugali' ),
		array( 'grekland', 'hellas', 'grækenland', 'greece', 'griechenland', 'kreikka', 'griekenland', 'grèce', 'grece', 'grikkland' ),
		array( 'slovenien', 'slovenia', 'slowenien', 'slovénie', 'slovenie', 'slovenija', 'slovenië' ),
		array( 'kroatien', 'kroatia', 'croatia', 'kroatië', 'croatie', 'kroatija' ),
		array( 'schweiz', 'sveits', 'switzerland', 'sveitsi', 'zwitserland', 'suisse', 'sviss' ),
		array( 'holland', 'nederland', 'nederländerna', 'nederlandene', 'netherlands', 'niederlande', 'alankomaat', 'pays-bas', 'holland' ),
		array( 'belgien', 'belgia', 'belgium', 'belgique', 'belgië', 'belgie' ),
		array( 'skottland', 'scotland', 'schottland', 'skotlanti', 'schotland', 'écosse', 'ecosse', 'uk', 'storbritannien', 'england', 'great britain', 'united kingdom' ),
		array( 'malta' ),
		array( 'bulgarien', 'bulgaria', 'bulgarie', 'bulgarije' ),
		array( 'kap verde', 'cape verde', 'kapverden', 'kapp verde', 'kap verdi', 'cap-vert', 'cap vert', 'kaapverdië', 'kap verde-öarna' ),
		array( 'costa rica' ),
		array( 'kuba', 'cuba' ),
		array( 'peru', 'pérou', 'perú' ),
		array( 'ecuador', 'équateur' ),
	);
	foreach ( $groups as $g ) {
		if ( in_array( $c, $g, true ) ) {
			return $g;
		}
	}
	return array( $c );
}

/* -------------------------------------------------------------------------
 * Export av sökhistoriken (för analys, t.ex. en schemalagd uppgift)
 * ---------------------------------------------------------------------- */

/** Hemlig nyckel för exporten. Skapas första gången, kan bytas i admin. */
function cvai_export_key( $renew = false ) {
	$key = (string) get_option( 'cvai_export_key', '' );
	if ( $renew || strlen( $key ) < 32 ) {
		$key = wp_generate_password( 40, false, false );
		update_option( 'cvai_export_key', $key, false );
	}
	return $key;
}

/** Nyckeln skickas som "Authorization: Bearer <nyckel>" eller "X-Cvai-Key: <nyckel>". */
function cvai_export_allowed( WP_REST_Request $req ) {
	$given = (string) $req->get_header( 'x_cvai_key' );
	if ( '' === $given ) {
		$auth = (string) $req->get_header( 'authorization' );
		if ( '' === $auth && isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$auth = sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
		}
		if ( preg_match( '/^Bearer\s+(\S+)$/i', trim( $auth ), $m ) ) {
			$given = $m[1];
		}
	}
	$key = (string) get_option( 'cvai_export_key', '' );
	if ( strlen( $key ) < 32 || '' === $given || ! hash_equals( $key, $given ) ) {
		return new WP_Error( 'cvai_forbidden', 'Fel eller saknad nyckel.', array( 'status' => 401 ) );
	}
	return true;
}

/** Maskerar e-postadresser och telefonnummer i kundens text. */
function cvai_mask_personal( $text ) {
	$text = preg_replace( '/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.[\p{L}]{2,}/u', '[e-post]', (string) $text );
	return preg_replace( '/(?<![\p{L}\p{N}])\+?\d[\d\s\-()]{6,}\d(?![\p{L}\p{N}])/u', '[telefon]', $text );
}

function cvai_rest_history( WP_REST_Request $req ) {
	global $wpdb;
	$tz   = wp_timezone();
	$from = (string) $req->get_param( 'fran' );
	$to   = (string) $req->get_param( 'till' );
	$from = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ? $from . ' 00:00:00' : wp_date( 'Y-m-d 00:00:00', time() - 7 * DAY_IN_SECONDS, $tz );
	$to   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ? $to . ' 23:59:59' : current_time( 'mysql' );

	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}cvai_log WHERE created BETWEEN %s AND %s ORDER BY created ASC LIMIT 5000",
			$from,
			$to
		),
		ARRAY_A
	);

	// Resornas namn i stället för bara id, per språk ur katalogen.
	$titles = array();
	$out    = array();
	foreach ( (array) $rows as $row ) {
		$lang = $row['lang'] ? $row['lang'] : cvai_default_lang();
		if ( ! isset( $titles[ $lang ] ) ) {
			$cat             = cvai_get_catalog( $lang );
			$titles[ $lang ] = array_map(
				function ( $c ) {
					return $c['title'];
				},
				array_merge( (array) $cat['cards'], (array) ( $cat['dests'] ?? array() ) )
			);
		}
		$ids    = array_values( array_filter( explode( ',', (string) $row['hits'] ) ) );
		$interp = json_decode( (string) $row['interpretation'], true );
		$out[]  = array(
			'tid'       => $row['created'],
			'sprak'     => $row['lang'],
			'besokare'  => (string) ( $row['visitor'] ?? '' ),
			'exempelknapp' => is_array( $interp ) && 'exempelknapp' === ( $interp['kalla'] ?? '' ),
			'intern'    => is_array( $interp ) && ! empty( $interp['intern'] ),
			'fraga'     => cvai_mask_personal( $row['query'] ),
			'fraga_sv'  => is_array( $interp ) && ! empty( $interp['fraga_sv'] ) ? cvai_mask_personal( $interp['fraga_sv'] ) : '',
			'status'    => $row['status'],
			'klick'     => cvai_clicks_readable( $row['clicks'] ?? '', $titles[ $lang ] ),
			'traffar'   => array_map(
				function ( $id ) use ( $titles, $lang ) {
					return $titles[ $lang ][ $id ] ?? $id;
				},
				$ids
			),
			'tolkning'  => is_array( $interp ) ? $interp : array(),
			'ms'        => (int) $row['ms'],
			'tokens_in' => (int) $row['tokens_in'],
			'tokens_ut' => (int) $row['tokens_out'],
			'kostnad_usd' => is_array( $interp ) && isset( $interp['usd'] ) ? (float) $interp['usd'] : null,
			'bevakning' => is_array( $interp ) && ! empty( $interp['bevakning'] ), // kunden bad om besked (e-post följer aldrig med)
		);
	}

	if ( 'csv' === strtolower( (string) $req->get_param( 'format' ) ) ) {
		$fh = fopen( 'php://temp', 'w+' );
		fputcsv( $fh, array( 'tid', 'sprak', 'besokare', 'exempelknapp', 'intern', 'fraga', 'fraga_sv', 'status', 'klick', 'traffar', 'tolkning', 'ms', 'tokens_in', 'tokens_ut', 'kostnad_usd', 'bevakning' ) );
		foreach ( $out as $o ) {
			$o['traffar']  = implode( ' | ', $o['traffar'] );
			$o['klick']    = implode( ' | ', array_map( function ( $k ) { return $k['namn'] . ' (' . $k['del'] . ' ' . $k['plats'] . ')'; }, $o['klick'] ) );
			$o['tolkning'] = wp_json_encode( $o['tolkning'], JSON_UNESCAPED_UNICODE );
			fputcsv( $fh, array_values( $o ) );
		}
		rewind( $fh );
		$csv = stream_get_contents( $fh );
		fclose( $fh );
		header( 'Content-Type: text/csv; charset=utf-8' );
		echo "\xEF\xBB\xBF" . $csv; // phpcs:ignore WordPress.Security.EscapeOutput -- CSV-data
		exit;
	}

	return new WP_REST_Response(
		array(
			'fran'     => $from,
			'till'     => $to,
			'antal'    => count( $out ),
			'max'      => 5000,
			'sokningar' => $out,
		),
		200
	);
}

/** Daglig rensning av gammal sökhistorik enligt inställningen. */
add_action(
	'init',
	function () {
		if ( ! wp_next_scheduled( 'cvai_cleanup_log' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'cvai_cleanup_log' );
		}
	}
);
add_action(
	'cvai_cleanup_log',
	function () {
		// Bevakningar sparas högst två år (det står i samtyckestexten), oberoende av loggens inställning.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}cvai_watch WHERE created < %s", wp_date( 'Y-m-d H:i:s', strtotime( '-2 years' ) ) ) );
		$months = (int) cvai_opt( 'log_months' );
		if ( $months <= 0 ) {
			return;
		}
		global $wpdb;
		$limit = wp_date( 'Y-m-d H:i:s', strtotime( '-' . $months . ' months' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}cvai_log WHERE created < %s", $limit ) );
	}
);
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'cvai_cleanup_log' );
	}
);

/**
 * Anonymt besökar-id: HMAC av IP-adressen med sajtens hemliga salt och aktuell månad.
 * Samma besökare får samma kod under en kalendermånad; IP-adressen sparas aldrig.
 */
function cvai_visitor_id() {
	return substr( hash_hmac( 'sha256', cvai_client_ip() . '|' . gmdate( 'Y-m' ), wp_salt( 'nonce' ) . 'cvai-besokare' ), 0, 10 );
}

/**
 * Sökning från inloggad personal (behörighet edit_posts). Inloggningskakan läses direkt,
 * eftersom REST utan nonce annars ser alla som utloggade – och en nonce i sidan går inte
 * att använda när sidan cachas.
 */
function cvai_is_internal_request() {
	$uid = (int) wp_validate_auth_cookie( '', 'logged_in' );
	return $uid > 0 && user_can( $uid, 'edit_posts' );
}

/**
 * Pris i dollar per miljon tokens: in, ut, läst från cachen. Skrivning till cachen kostar
 * 1,25 × in (5 minuter) eller 2 × in (1 timme). Okänd modell = null.
 */
function cvai_model_price( $model ) {
	$prices = array(
		'claude-sonnet-5-5' => array( 2, 10, 0.10 ),
		'claude-sonnet-5'   => array( 2, 10, 0.20 ),
		'claude-haiku-5-5'  => array( 0.10, 0.50, 0.01 ),
		'claude-opus-5-5'   => array( 4, 20, 0.20 ),
		'claude-opus-5'     => array( 5, 25, 0.50 ),
		'claude-fable-5-2'  => array( 8, 40, 0.20 ),
	);
	$prices = apply_filters( 'cvai_model_prices', $prices );
	return $prices[ (string) $model ] ?? null;
}

/** Vad ett anrop kostade i dollar, utifrån usage-svaret från Anthropic. */
function cvai_cost_usd( $model, $usage, $ttl = '5m' ) {
	$p = cvai_model_price( $model );
	if ( ! $p ) {
		return null;
	}
	$in    = (int) ( $usage['input_tokens'] ?? 0 );
	$read  = (int) ( $usage['cache_read_input_tokens'] ?? 0 );
	$write = (int) ( $usage['cache_creation_input_tokens'] ?? 0 );
	$out   = (int) ( $usage['output_tokens'] ?? 0 );
	return ( $in * $p[0] + $read * $p[2] + $write * $p[0] * ( '1h' === $ttl ? 2 : 1.25 ) + $out * $p[1] ) / 1e6;
}

/** Kostnad för en rad i sökhistoriken i kronor. Äldre rader utan sparad kostnad uppskattas (exakt = false). */
function cvai_row_cost_kr( $row, $interp ) {
	$kurs = (float) cvai_opt( 'kr_per_usd' );
	if ( is_array( $interp ) && isset( $interp['usd'] ) ) {
		return array( (float) $interp['usd'] * $kurs, true );
	}
	if ( ! (int) $row->tokens_in && ! (int) $row->tokens_out ) {
		return array( null, true );
	}
	$model = is_array( $interp ) && ! empty( $interp['modell'] ) ? $interp['modell'] : cvai_opt( 'model' );
	$usd   = cvai_cost_usd( $model, array( 'input_tokens' => (int) $row->tokens_in, 'output_tokens' => (int) $row->tokens_out ) );
	return array( null === $usd ? null : $usd * $kurs, false );
}

/** Sparar sökningen och returnerar dess id (0 om sökhistoriken är avstängd). */
function cvai_log( $lang, $q, $ids, $interp, $ms, $tin, $tout, $status ) {
	if ( ! cvai_opt( 'log_enabled' ) ) {
		return 0;
	}
	global $wpdb;
	$wpdb->insert(
		$wpdb->prefix . 'cvai_log',
		array(
			'created'        => current_time( 'mysql' ),
			'lang'           => $lang,
			'query'          => $q,
			'hits'           => implode( ',', (array) $ids ),
			'interpretation' => wp_json_encode( $interp, JSON_UNESCAPED_UNICODE ),
			'ms'             => $ms,
			'tokens_in'      => $tin,
			'tokens_out'     => $tout,
			'status'         => $status,
			'visitor'        => cvai_visitor_id(),
		)
	);
	return (int) $wpdb->insert_id;
}

/** Kort signatur så att klick bara kan registreras på sökningar som sajten själv har svarat på. */
function cvai_click_token( $log_id ) {
	return substr( hash_hmac( 'sha256', 'klick|' . (int) $log_id, wp_salt( 'nonce' ) . 'cvai-klick' ), 0, 16 );
}

/** POST /cvai/v1/klick {sok, token, id, del, plats} – registrerar vilken länk kunden klickade på. */
function cvai_rest_click( WP_REST_Request $req ) {
	if ( ! cvai_same_origin() ) {
		return new WP_REST_Response( null, 403 );
	}
	$log_id = (int) $req->get_param( 'sok' );
	$token  = (string) $req->get_param( 'token' );
	$id     = (string) $req->get_param( 'id' );
	$del    = (string) $req->get_param( 'del' );
	$plats  = (int) $req->get_param( 'plats' );
	if ( $log_id <= 0 || ! hash_equals( cvai_click_token( $log_id ), $token ) || ! preg_match( '/^[PED]\d{1,10}$/', $id ) || ! in_array( $del, array( 'best', 'also', 'dest' ), true ) || $plats < 1 || $plats > 20 ) {
		return new WP_REST_Response( null, 400 );
	}
	global $wpdb;
	$table = $wpdb->prefix . 'cvai_log';
	$row   = $wpdb->get_row( $wpdb->prepare( "SELECT created, clicks FROM $table WHERE id = %d", $log_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( ! $row || strtotime( $row->created ) < strtotime( current_time( 'mysql' ) ) - DAY_IN_SECONDS ) {
		return new WP_REST_Response( null, 404 );
	}
	$clicks = array_filter( explode( ',', (string) $row->clicks ) );
	$entry  = $id . ':' . $del . ':' . $plats;
	// Samma kort klickat igen (t.ex. klick + mittenklick, eller tillbaka och klick igen) räknas en gång.
	if ( count( $clicks ) < 30 && ! in_array( $entry, $clicks, true ) ) {
		$clicks[] = $entry;
		$wpdb->update( $table, array( 'clicks' => implode( ',', $clicks ) ), array( 'id' => $log_id ) );
	}
	return new WP_REST_Response( null, 204 );
}

/* -------------------------------------------------------------------------
 * Bevakningar: "Vi har ingen sådan resa än – vill du ha besked?"
 * ---------------------------------------------------------------------- */

/** Vandring, cykel eller okänt utifrån AI:ns tolkning av aktiviteten (alla språk). */
function cvai_watch_type( $activity ) {
	$a    = mb_strtolower( (string) $activity );
	$hike = (bool) preg_match( '/vandr|fottur|vandre|hik|walk|wander|vaell|randonn|gang|göng|senderis|camin|trekking/u', $a );
	$bike = (bool) preg_match( '/cykl|cykel|sykl|sykk|bike|cycl|rad|fiets|pyör|vélo|velo|gravel|hjól|bici|cicl/u', $a );
	return ( $hike xor $bike ) ? ( $hike ? 'hike' : 'bike' ) : '';
}

/** Gruppnyckel för området: första landet som platsfiltret känner igen, annars texten. */
function cvai_watch_place_key( $place ) {
	$pf = cvai_place_filter( (string) $place );
	return mb_substr( $pf ? $pf[0] : mb_strtolower( trim( (string) $place ) ), 0, 100 );
}

function cvai_watch_unsub_token( $id, $email ) {
	return substr( hash_hmac( 'sha256', 'cvai-watch|' . $id . '|' . strtolower( $email ), wp_salt( 'auth' ) ), 0, 32 );
}

function cvai_watch_unsub_url( $id, $email ) {
	return add_query_arg( array( 'action' => 'cvai_avreg', 'id' => (int) $id, 't' => cvai_watch_unsub_token( $id, $email ) ), admin_url( 'admin-post.php' ) );
}

/** POST /cvai/v1/bevaka {sok, token, email, samtycke} – sparar en bevakning kopplad till sökningen. */
function cvai_rest_watch( WP_REST_Request $req ) {
	$log_id = (int) $req->get_param( 'sok' );
	$lang   = sanitize_key( (string) $req->get_param( 'lang' ) );
	$fail   = function ( $code ) use ( $lang ) {
		return new WP_REST_Response( array( 'error' => cvai_t( 'watch_err', $lang ? $lang : cvai_default_lang() ) ), $code );
	};
	if ( ! cvai_same_origin() ) {
		return $fail( 403 );
	}
	$email = sanitize_email( (string) $req->get_param( 'email' ) );
	if ( ! $email || ! is_email( $email ) || ! rest_sanitize_boolean( $req->get_param( 'samtycke' ) ) ) {
		return $fail( 400 );
	}
	if ( $log_id <= 0 || ! hash_equals( cvai_click_token( $log_id ), (string) $req->get_param( 'token' ) ) ) {
		return $fail( 400 );
	}
	$rl  = 'cvai_wrl_' . md5( cvai_client_ip() );
	$cnt = (int) get_transient( $rl );
	if ( $cnt >= 10 ) {
		return $fail( 429 );
	}
	set_transient( $rl, $cnt + 1, HOUR_IN_SECONDS );

	global $wpdb;
	$log = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}cvai_log WHERE id = %d", $log_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( ! $log || strtotime( $log->created ) < strtotime( current_time( 'mysql' ) ) - DAY_IN_SECONDS ) {
		return $fail( 404 );
	}
	$interp = json_decode( (string) $log->interpretation, true );
	$interp = is_array( $interp ) ? $interp : array();
	$place  = (string) ( $interp['land'] ?? '' );
	$act    = (string) ( $interp['aktivitet'] ?? '' );
	$row    = array(
		'created'   => current_time( 'mysql' ),
		'email'     => strtolower( $email ),
		'lang'      => (string) $log->lang,
		'query'     => (string) $log->query,
		'query_sv'  => (string) ( $interp['fraga_sv'] ?? '' ),
		'place'     => mb_substr( $place, 0, 190 ),
		'place_key' => cvai_watch_place_key( $place ),
		'activity'  => mb_substr( $act, 0, 100 ),
		'type'      => cvai_watch_type( $act ),
		'log_id'    => $log_id,
		'status'    => 'aktiv',
	);
	$table = $wpdb->prefix . 'cvai_watch';
	// Samma e-post och samma område/aktivitet: uppdatera i stället för att spara en dubblett.
	$old = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE email = %s AND place_key = %s AND type = %s AND status = 'aktiv'", $row['email'], $row['place_key'], $row['type'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( $old ) {
		$wpdb->update( $table, $row, array( 'id' => $old ) );
	} else {
		$wpdb->insert( $table, $row );
	}
	$interp['bevakning'] = 1;
	$wpdb->update( $wpdb->prefix . 'cvai_log', array( 'interpretation' => wp_json_encode( $interp, JSON_UNESCAPED_UNICODE ) ), array( 'id' => $log_id ) );
	return new WP_REST_Response( array( 'ok' => true ), 200 );
}

/** Avregistreringslänken i mejlen: tar bort alla bevakningar för e-postadressen. */
function cvai_watch_unsubscribe() {
	global $wpdb;
	$id    = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
	$t     = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	$table = $wpdb->prefix . 'cvai_watch';
	$row   = $id ? $wpdb->get_row( $wpdb->prepare( "SELECT id, email, lang FROM $table WHERE id = %d", $id ) ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$lang  = $row ? $row->lang : cvai_default_lang();
	if ( $row && hash_equals( cvai_watch_unsub_token( $row->id, $row->email ), $t ) ) {
		$wpdb->delete( $table, array( 'email' => $row->email ) );
	}
	// Även en redan använd länk visar samma besked (raden är borta).
	wp_die( esc_html( cvai_t( 'unsub_done', $lang ) ), 'Cykla & Vandra', array( 'response' => 200, 'link_url' => home_url( '/' ), 'link_text' => 'cyklavandra.se' ) );
}
add_action( 'admin_post_nopriv_cvai_avreg', 'cvai_watch_unsubscribe' );
add_action( 'admin_post_cvai_avreg', 'cvai_watch_unsubscribe' );

/**
 * Aktiva bevakningar grupperade per språk, område och aktivitet, med resor i den svenska
 * katalogen som nu matchar (samma plats och aktivitet).
 */
function cvai_watch_groups() {
	global $wpdb;
	$rows   = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}cvai_watch WHERE status = 'aktiv' ORDER BY created DESC" ); // phpcs:ignore
	$groups = array();
	foreach ( (array) $rows as $r ) {
		$k = $r->lang . '|' . $r->place_key . '|' . $r->type;
		if ( ! isset( $groups[ $k ] ) ) {
			$groups[ $k ] = array( 'key' => $k, 'lang' => $r->lang, 'place' => $r->place ? $r->place : '(inget område)', 'type' => $r->type, 'rows' => array(), 'matches' => array() );
		}
		$groups[ $k ]['rows'][] = $r;
	}
	$catalogs = array();
	foreach ( $groups as $k => $g ) {
		$pf = cvai_place_filter( $g['place'] );
		if ( ! $pf ) {
			continue;
		}
		if ( ! isset( $catalogs[ $g['lang'] ] ) ) {
			$catalogs[ $g['lang'] ] = cvai_get_catalog( $g['lang'] );
		}
		$cat = $catalogs[ $g['lang'] ];
		foreach ( (array) ( $cat['items'] ?? array() ) as $id => $it ) {
			if ( empty( $it['land'] ) || ! cvai_in_place( $it['land'], $pf ) ) {
				continue;
			}
			// Fel aktivitet bort; resor utan aktivitetstagg behålls (som i förfiltret).
			if ( ( 'hike' === $g['type'] && empty( $it['hike'] ) && ! empty( $it['bike'] ) ) || ( 'bike' === $g['type'] && empty( $it['bike'] ) && ! empty( $it['hike'] ) ) ) {
				continue;
			}
			if ( isset( $cat['cards'][ $id ] ) ) {
				$groups[ $k ]['matches'][ $id ] = $cat['cards'][ $id ];
			}
		}
	}
	return $groups;
}

/** Skickar bevakningsmejlet till en grupp (ett mejl per person) och markerar dem som meddelade. */
function cvai_watch_send( $group, $subject, $body, $trip_ids ) {
	global $wpdb;
	$lines = array();
	foreach ( $trip_ids as $id ) {
		if ( isset( $group['matches'][ $id ] ) ) {
			$lines[] = '- ' . $group['matches'][ $id ]['title'] . ': ' . $group['matches'][ $id ]['url'];
		}
	}
	$sent = 0;
	foreach ( $group['rows'] as $r ) {
		$text = strtr( $body, array( '{fraga}' => $r->query, '{resor}' => implode( "\n", $lines ) ) );
		$text .= "\n\n" . strtr( cvai_t( 'mail_unsub', $r->lang ), array( '{avregistrera}' => cvai_watch_unsub_url( $r->id, $r->email ) ) );
		if ( wp_mail( $r->email, $subject, $text, array( 'Reply-To: ' . get_option( 'admin_email' ) ) ) ) {
			$wpdb->update( $wpdb->prefix . 'cvai_watch', array( 'status' => 'meddelad', 'notified' => current_time( 'mysql' ) ), array( 'id' => $r->id ) );
			$sent++;
		}
	}
	return $sent;
}

/**
 * Länk till en resa/destination i sökhistoriken: resans svenska namn, länkad till sidan på
 * sökningens språk (den sida kunden såg). Id:t visas om sidan inte finns längre.
 */
function cvai_admin_trip_link( $id, $cards ) {
	$pid = (int) substr( (string) $id, 1 );
	$url = $cards[ $id ]['url'] ?? ( $pid ? get_permalink( $pid ) : '' );
	$name = $cards[ $id ]['title'] ?? '';
	if ( $pid && get_post( $pid ) ) {
		$sv = (int) apply_filters( 'wpml_object_id', $pid, get_post_type( $pid ), true, cvai_default_lang() );
		$name = get_the_title( $sv ? $sv : $pid );
	}
	if ( '' === $name ) {
		return esc_html( $id );
	}
	return $url ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $name ) . '</a>' : esc_html( $name );
}

/** "P123:best:1,D9:dest:1" → läsbar lista med namn. */
function cvai_clicks_readable( $raw, $titles ) {
	$names = array( 'best' => 'bäst', 'also' => 'alternativ', 'dest' => 'destination' );
	$out   = array();
	foreach ( array_filter( explode( ',', (string) $raw ) ) as $c ) {
		$p     = explode( ':', $c );
		$out[] = array(
			'namn'  => $titles[ $p[0] ] ?? $p[0],
			'del'   => $names[ $p[1] ?? '' ] ?? ( $p[1] ?? '' ),
			'plats' => (int) ( $p[2] ?? 0 ),
		);
	}
	return $out;
}

/* -------------------------------------------------------------------------
 * Jämför upplägg (admin): kör frågor med olika katalog/modell utan att ändra
 * inställningarna för kunderna. Varje anrop är ett eget REST-anrop från sidan.
 * ---------------------------------------------------------------------- */

function cvai_compare_setups() {
	return array(
		'A' => array( 'namn' => 'Nuvarande: hela katalogen, Sonnet', 'catalog_mode' => 'full', 'prefilter' => 0, 'model' => 'claude-sonnet-5-5' ),
		'B' => array( 'namn' => 'Bantad katalog, Sonnet', 'catalog_mode' => 'slim', 'prefilter' => 0, 'model' => 'claude-sonnet-5-5' ),
		'C' => array( 'namn' => 'Bantad + förfilter, Sonnet', 'catalog_mode' => 'slim', 'prefilter' => 1, 'model' => 'claude-sonnet-5-5' ),
		'D' => array( 'namn' => 'Bantad + förfilter, Haiku', 'catalog_mode' => 'slim', 'prefilter' => 1, 'model' => 'claude-haiku-5-5' ),
		'E' => array( 'namn' => 'Bantad, Haiku', 'catalog_mode' => 'slim', 'prefilter' => 0, 'model' => 'claude-haiku-5-5' ),
	);
}

/** POST /cvai/v1/jamfor {setup, q} – en sökning med ett upplägg. Loggas som intern jämförelse. */
function cvai_rest_compare( WP_REST_Request $req ) {
	$setups = cvai_compare_setups();
	$id     = strtoupper( (string) $req->get_param( 'setup' ) );
	$q      = (string) $req->get_param( 'q' );
	if ( ! isset( $setups[ $id ] ) ) {
		return new WP_REST_Response( array( 'error' => 'Okänt upplägg' ), 400 );
	}
	$GLOBALS['cvai_override'] = array(
		'_test'        => 1,
		'catalog_mode' => $setups[ $id ]['catalog_mode'],
		'prefilter'    => $setups[ $id ]['prefilter'],
		'model'        => $setups[ $id ]['model'],
		'cache_ttl'    => 'off', // jämförbara siffror
		'log_enabled'  => 1,
	);
	$inner = new WP_REST_Request( 'POST', '/cvai/v1/search' );
	$inner->set_param( 'q', $q );
	$inner->set_param( 'lang', cvai_default_lang() );
	$t0  = microtime( true );
	$res = cvai_rest_search( $inner );
	$ms  = (int) round( ( microtime( true ) - $t0 ) * 1000 );
	unset( $GLOBALS['cvai_override'] );

	$d   = $res instanceof WP_REST_Response ? $res->get_data() : array();
	$row = null;
	if ( ! empty( $d['sok'] ) ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}cvai_log WHERE id = %d", (int) $d['sok'] ) );
	}
	$interp = $row ? json_decode( (string) $row->interpretation, true ) : array();
	return new WP_REST_Response(
		array(
			'setup'     => $id,
			'model'     => $setups[ $id ]['model'],
			'status'    => $res instanceof WP_REST_Response ? $res->get_status() : 500,
			'fel'       => (string) ( $d['error'] ?? '' ),
			'bast'      => array_column( (array) ( $d['hits'] ?? array() ), 'title' ),
			'alt'       => array_column( (array) ( $d['alternatives'] ?? array() ), 'title' ),
			'dest'      => array_column( (array) ( $d['destinations'] ?? array() ), 'title' ),
			'tokens_in' => $row ? (int) $row->tokens_in : 0,
			'tokens_ut' => $row ? (int) $row->tokens_out : 0,
			'ms'        => $ms,
			'katalog'   => (string) ( $interp['katalog'] ?? '' ),
			'regler'    => (string) ( $interp['regler'] ?? '' ),
			'rattat'    => (string) ( $interp['korrigerade_id'] ?? '' ),
		),
		200
	);
}

/** Fliken "Bevakningar": kunder som vill ha besked när en resa finns, per språk, område och aktivitet. */
function cvai_watch_page( $groups ) {
	global $wpdb;
	$msg = '';
	if ( isset( $_POST['cvai_watch_send'] ) && check_admin_referer( 'cvai_watch' ) ) {
		$k = sanitize_text_field( wp_unslash( $_POST['grupp'] ?? '' ) );
		if ( isset( $groups[ $k ] ) ) {
			$ids  = array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['resor'] ?? array() ) );
			$sent = cvai_watch_send( $groups[ $k ], sanitize_text_field( wp_unslash( $_POST['amne'] ?? '' ) ), sanitize_textarea_field( wp_unslash( $_POST['text'] ?? '' ) ), $ids );
			$msg  = $sent . ' mejl skickade.';
			$groups = cvai_watch_groups();
		}
	}
	if ( isset( $_POST['cvai_watch_delete'] ) && check_admin_referer( 'cvai_watch' ) ) {
		$wpdb->delete( $wpdb->prefix . 'cvai_watch', array( 'id' => (int) $_POST['cvai_watch_delete'] ) );
		$msg    = 'Bevakningen är borttagen.';
		$groups = cvai_watch_groups();
	}
	$types = array( 'hike' => 'vandring', 'bike' => 'cykel', '' => 'alla aktiviteter' );
	$sent_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cvai_watch WHERE status = 'meddelad'" ); // phpcs:ignore
	?>
	<?php if ( $msg ) : ?><div class="notice notice-success inline"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>
	<p>När sökningen inte hittar någon resa kan kunden lämna sin e-post för att få besked när en passande resa finns. Bevakningarna grupperas per språk, område och aktivitet. Matchande resor är resor i katalogen som nu ligger i området (och har rätt aktivitet). Mejlet skickas ett per person, med kundens egen fråga och en avregistreringslänk. Bevakningar raderas automatiskt efter två år.</p>
	<?php if ( ! $groups ) : ?>
		<p><em>Inga aktiva bevakningar.</em><?php echo $sent_count ? esc_html( ' ' . $sent_count . ' har redan fått besked.' ) : ''; ?></p>
		<?php return; ?>
	<?php endif; ?>
	<?php
	uasort( $groups, function ( $a, $b ) {
		return ( ! empty( $b['matches'] ) <=> ! empty( $a['matches'] ) ) ?: count( $b['rows'] ) <=> count( $a['rows'] );
	} );
	foreach ( $groups as $g ) :
		$lang = $g['lang'];
		?>
		<div style="background:#fff;border:1px solid #c3c4c7;border-radius:6px;padding:12px 16px;margin:14px 0">
			<h3 style="margin:0 0 6px"><?php echo esc_html( $g['place'] . ' · ' . $types[ $g['type'] ] . ' · ' . ucfirst( cvai_lang_name( $lang ) ) . ' · ' . count( $g['rows'] ) . ( 1 === count( $g['rows'] ) ? ' person' : ' personer' ) ); ?></h3>
			<table class="widefat striped" style="margin:8px 0">
				<thead><tr><th style="width:120px">Datum</th><th>Fråga</th><th style="width:220px">E-post</th><th style="width:90px"></th></tr></thead>
				<tbody>
				<?php foreach ( $g['rows'] as $r ) : ?>
					<tr>
						<td><?php echo esc_html( substr( $r->created, 0, 10 ) ); ?></td>
						<td><?php echo esc_html( $r->query ); ?><?php if ( $r->query_sv ) : ?><div style="color:#646970;font-style:italic">Svenska: <?php echo esc_html( $r->query_sv ); ?></div><?php endif; ?></td>
						<td><?php echo esc_html( $r->email ); ?></td>
						<td><form method="post" onsubmit="return confirm('Ta bort bevakningen?')"><?php wp_nonce_field( 'cvai_watch' ); ?><button class="button-link" name="cvai_watch_delete" value="<?php echo (int) $r->id; ?>">Ta bort</button></form></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( ! $g['matches'] ) : ?>
				<p class="description">Inga resor matchar ännu<?php echo '(inget område)' === $g['place'] ? ' – kunden angav inget område, så det här får du bedöma själv utifrån frågorna' : ''; ?>.</p>
			<?php else : ?>
				<details>
					<summary style="cursor:pointer"><strong><?php echo esc_html( count( $g['matches'] ) . ( 1 === count( $g['matches'] ) ? ' resa matchar nu' : ' resor matchar nu' ) ); ?></strong> – välj resor och skicka besked</summary>
					<form method="post" style="margin-top:10px">
						<?php wp_nonce_field( 'cvai_watch' ); ?>
						<input type="hidden" name="grupp" value="<?php echo esc_attr( $g['key'] ); ?>">
						<p>
						<?php foreach ( $g['matches'] as $id => $c ) : ?>
							<label style="display:block"><input type="checkbox" name="resor[]" value="<?php echo esc_attr( $id ); ?>" checked> <a href="<?php echo esc_url( $c['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $c['title'] ); ?></a></label>
						<?php endforeach; ?>
						</p>
						<p><label>Ämne<br><input type="text" class="large-text" name="amne" value="<?php echo esc_attr( cvai_t( 'mail_subject', $lang ) ); ?>"></label></p>
						<p><label>Text (<code>{fraga}</code> = kundens fråga, <code>{resor}</code> = de valda resorna; avregistreringslänken läggs till automatiskt)<br>
							<textarea class="large-text" rows="10" name="text"><?php echo esc_textarea( cvai_t( 'mail_body', $lang ) ); ?></textarea></label></p>
						<p><button class="button button-primary" name="cvai_watch_send" value="1" onclick="return confirm('Skicka mejlet till <?php echo (int) count( $g['rows'] ); ?> person(er)?')">Skicka till <?php echo esc_html( count( $g['rows'] ) . ( 1 === count( $g['rows'] ) ? ' person' : ' personer' ) ); ?></button>
							<span class="description">Mejlen skickas från sajten med svarsadress <?php echo esc_html( get_option( 'admin_email' ) ); ?>.</span></p>
					</form>
				</details>
			<?php endif; ?>
		</div>
	<?php endforeach; ?>
	<?php if ( $sent_count ) : ?><p class="description"><?php echo esc_html( $sent_count . ' bevakningar har redan fått besked (sparas till de är två år gamla).' ); ?></p><?php endif; ?>
	<?php
}

/** Fliken "Jämför upplägg" på adminsidan AI-sök. */
function cvai_compare_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$default_q = "5 personer som vill till Frankrike och vandra, gärna längst kusten. Juni månad\nHej. 2 personer vana vandrare söker vandring med vin eller cykling vår eller höst 2027\n4 personer, sol och bad, långa vandringar minst 25 km per dag\nGravel cykel typ 70-80 km per dag, 4 pers, gärna Italien med mycket bra mat och vin. Typ mars eller april månad. 4-5 dagar.\nVi har rest med er tidigare, cykelresa på egen hand 2023 till Piemonte och 2024 till Toscana … Vi har tittat på Apulien.";
	?>
	<div class="cvai-jamfor">
		<p>Kör frågorna med olika katalog och modell, med sajtens riktiga extraregler. Kundernas sökningar påverkas inte. Varje fråga och upplägg är ett riktigt anrop till Claude och kostar pengar (uppskattning visas). Anropen loggas som interna jämförelser och hoppas över i veckoanalysen. Cachning är avstängd i testet.</p>
		<p><label><strong>Frågor</strong> (en per rad)<br><textarea id="cvai-cq" class="large-text" rows="6"><?php echo esc_textarea( $default_q ); ?></textarea></label></p>
		<p><strong>Upplägg:</strong>
			<?php foreach ( cvai_compare_setups() as $k => $s ) : ?>
				<label style="margin-right:14px"><input type="checkbox" class="cvai-cs" value="<?php echo esc_attr( $k ); ?>" <?php checked( 'E' !== $k ); ?>> <?php echo esc_html( $k . ' – ' . $s['namn'] ); ?></label>
			<?php endforeach; ?>
		</p>
		<p><label>Varv: <select id="cvai-cr"><option>1</option><option>2</option><option>3</option></select></label>
			<button class="button button-primary" id="cvai-cgo">Kör jämförelse</button> <span id="cvai-cstatus"></span></p>
		<div id="cvai-cout"></div>
		<p class="description">Kostnad räknas med Sonnet 5.5 $2/$10 och Haiku 5.5 $0,10/$0,50 per miljon tokens (in/ut), <?php echo esc_html( number_format_i18n( (float) cvai_opt( 'kr_per_usd' ), 2 ) ); ?> kr per dollar (inställning på fliken Inställningar), utan cachning.</p>
	</div>
	<style>#cvai-cout table{border-collapse:collapse;margin-top:10px;width:100%}#cvai-cout td,#cvai-cout th{border:1px solid #c3c4c7;padding:6px 8px;vertical-align:top;font-size:13px}#cvai-cout th{background:#f6f7f7;text-align:left}#cvai-cout .m{color:#646970;font-size:12px}#cvai-cout ol{margin:0 0 0 18px}</style>
	<script>
	(function(){
		var url=<?php echo wp_json_encode( esc_url_raw( rest_url( 'cvai/v1/jamfor' ) ) ); ?>, nonce=<?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?>;
		var names=<?php echo wp_json_encode( wp_list_pluck( cvai_compare_setups(), 'namn' ) ); ?>;
		var price={'claude-sonnet-5-5':[2,10],'claude-haiku-5-5':[0.1,0.5]}, kurs=<?php echo wp_json_encode( (float) cvai_opt( 'kr_per_usd' ) ); ?>;
		function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
		function kr(r){var p=price[r.model]||[0,0];return (r.tokens_in*p[0]+r.tokens_ut*p[1])/1e6*kurs;}
		document.getElementById('cvai-cgo').addEventListener('click',function(){
			var qs=document.getElementById('cvai-cq').value.split('\n').map(function(s){return s.trim();}).filter(function(s){return s.length>4;});
			var setups=[].slice.call(document.querySelectorAll('.cvai-cs:checked')).map(function(b){return b.value;});
			var rounds=+document.getElementById('cvai-cr').value, jobs=[], res={}, btn=this, st=document.getElementById('cvai-cstatus');
			for(var r=1;r<=rounds;r++) qs.forEach(function(q,i){setups.forEach(function(s){jobs.push({q:q,i:i,s:s,r:r});});});
			btn.disabled=true; var done=0;
			function draw(){
				var h='<table><tr><th style="width:22%">Fråga</th>'+setups.map(function(s){return '<th>'+esc(s+' – '+names[s])+'</th>';}).join('')+'</tr>', sum={};
				qs.forEach(function(q,i){h+='<tr><td>'+esc(q)+'</td>'+setups.map(function(s){var c='';for(var r=1;r<=rounds;r++){var x=res[i+s+r];if(!x){c+=r>1?'':'…';continue;}
					sum[s]=sum[s]||{n:0,kr:0,ms:0,tin:0};sum[s].n++;sum[s].kr+=kr(x);sum[s].ms+=x.ms;sum[s].tin+=x.tokens_in;
					c+=(rounds>1?'<div class="m">Varv '+r+'</div>':'')+(x.fel?'<b style="color:#b32d2e">'+esc(x.fel)+'</b>':'<ol>'+x.bast.map(function(t){return'<li>'+esc(t)+'</li>';}).join('')+'</ol>')+
					(x.alt.length?'<div class="m">Alt: '+esc(x.alt.join(' · '))+'</div>':'')+(x.dest.length?'<div class="m">Dest: '+esc(x.dest.join(' · '))+'</div>':'')+
					'<div class="m">'+x.tokens_in+' in / '+x.tokens_ut+' ut · '+(x.ms/1000).toFixed(1)+' s · '+kr(x).toFixed(2)+' kr<br>'+esc(x.katalog)+(x.rattat?'<br>Rättat: '+esc(x.rattat):'')+'</div>';}
					return '<td>'+c+'</td>';}).join('')+'</tr>';});
				h+='<tr><th>Snitt per sökning</th>'+setups.map(function(s){var m=sum[s];return '<th>'+(m?Math.round(m.tin/m.n)+' tokens in · '+(m.ms/m.n/1000).toFixed(1)+' s · '+(m.kr/m.n).toFixed(2)+' kr':'')+'</th>';}).join('')+'</tr></table>';
				document.getElementById('cvai-cout').innerHTML=h;
			}
			function next(){
				if(!jobs.length){btn.disabled=false;st.textContent='Klart.';return;}
				var j=jobs.shift(); st.textContent='Kör '+(++done)+' av '+(done+jobs.length)+' …';
				fetch(url,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-WP-Nonce':nonce},body:JSON.stringify({setup:j.s,q:j.q})})
					.then(function(r){return r.json();}).then(function(x){res[j.i+j.s+j.r]=x;}).catch(function(e){res[j.i+j.s+j.r]={fel:String(e),bast:[],alt:[],dest:[],tokens_in:0,tokens_ut:0,ms:0};})
					.then(function(){draw();next();});
			}
			draw(); next();
		});
	})();
	</script>
	<?php
}

/* -------------------------------------------------------------------------
 * Shortcode
 * ---------------------------------------------------------------------- */

// Kartan [resekarta] (ett annat tillägg) döljs automatiskt när kunden söker: lägg den i cvai-dolj.
add_filter(
	'do_shortcode_tag',
	function ( $output, $tag ) {
		if ( 'resekarta' === $tag && is_string( $output ) && '' !== $output ) {
			return '<div class="cvai-dolj">' . $output . '</div>';
		}
		return $output;
	},
	10,
	2
);

add_shortcode( 'cv_ai_sok', 'cvai_shortcode' );
function cvai_shortcode( $atts ) {
	$lang = cvai_current_lang();
	$atts = shortcode_atts(
		array(
			'platshallare'  => '',
			'knapp'         => '',
			'exempel'       => 'ja',
			'exempelfragor' => '', // egna exempel för just den här sidan, separerade med |
			'dolj'          => '', // CSS-väljare för mer som ska döljas vid sökning (utöver klassen cvai-dolj)
		),
		$atts,
		'cv_ai_sok'
	);

	wp_enqueue_style( 'cvai', CVAI_URL . 'assets/cvai.css', array(), CVAI_VERSION );
	wp_enqueue_script( 'cvai', CVAI_URL . 'assets/cvai.js', array(), CVAI_VERSION, true );

	$examples = array();
	if ( 'nej' !== $atts['exempel'] && 'no' !== $atts['exempel'] ) {
		if ( $atts['exempelfragor'] ) {
			$examples = array_map( 'trim', explode( '|', $atts['exempelfragor'] ) );
		} else {
			$examples = array_map( 'trim', explode( "\n", cvai_examples_for( $lang ) ) );
		}
		$examples = array_values( array_filter( $examples ) );
	}

	wp_localize_script(
		'cvai',
		'cvaiData',
		array(
			'endpoint' => esc_url_raw( rest_url( 'cvai/v1/search' ) ),
			'clickUrl' => esc_url_raw( rest_url( 'cvai/v1/klick' ) ),
			'lang'     => $lang,
			'examples' => $examples,
			'i18n'     => cvai_js_strings( $lang ),
		)
	);

	$placeholder = $atts['platshallare'] ? $atts['platshallare'] : cvai_t( 'placeholder', $lang );
	$button      = $atts['knapp'] ? $atts['knapp'] : cvai_t( 'button', $lang );

	ob_start();
	?>
	<div class="cvai" data-cvai data-cvai-hide="<?php echo esc_attr( trim( (string) $atts['dolj'] ) ); ?>" lang="<?php echo esc_attr( $lang ); ?>" style="<?php echo esc_attr( cvai_style_vars() ); ?>">
		<form class="cvai-form" novalidate>
			<label class="screen-reader-text" for="cvai-q"><?php echo esc_html( cvai_t( 'label', $lang ) ); ?></label>
			<textarea id="cvai-q" class="cvai-q" rows="3" maxlength="600" placeholder="<?php echo esc_attr( $placeholder ); ?>"></textarea>
			<div class="cvai-row">
				<span class="cvai-hint"><?php echo esc_html( cvai_t( 'hint', $lang ) ); ?></span>
				<button type="submit" class="cvai-go"><?php echo esc_html( $button ); ?></button>
			</div>
		</form>
		<div class="cvai-chips"></div>
		<div class="cvai-status" aria-live="polite"></div>
		<div class="cvai-out"></div>
	</div>
	<?php
	return ob_get_clean();
}

/** Exempelfrågor för ett språk: egna från inställningarna, annars inbyggda. */
function cvai_examples_for( $lang ) {
	$is_default = ! cvai_has_wpml() || $lang === cvai_default_lang();
	if ( $is_default ) {
		$own = trim( (string) cvai_opt( 'examples' ) );
	} else {
		$by  = (array) cvai_opt( 'examples_by_lang' );
		$own = trim( (string) ( $by[ $lang ] ?? '' ) );
	}
	return '' !== $own ? $own : cvai_t( 'examples', $lang );
}

function cvai_style_vars() {
	$map = array(
		'color_text'     => '--cvai-text',
		'color_muted'    => '--cvai-muted',
		'color_button'   => '--cvai-green',
		'color_btn_text' => '--cvai-btn-text',
		'color_accent'   => '--cvai-accent',
		'color_card'     => '--cvai-card',
		'color_border'   => '--cvai-line',
	);
	$css = '';
	foreach ( $map as $opt => $var ) {
		$c = sanitize_hex_color( (string) cvai_opt( $opt ) );
		if ( $c ) {
			$css .= $var . ':' . $c . ';';
		}
	}
	$css .= '--cvai-radius:' . max( 0, min( 40, (int) cvai_opt( 'radius' ) ) ) . 'px;';
	return $css;
}

/* -------------------------------------------------------------------------
 * Admin: Cykla&Vandra → AI-sök (gemensam meny från cyklavandra-meny.php)
 * ---------------------------------------------------------------------- */

add_action(
	'admin_menu',
	function () {
		add_submenu_page( Cyklavandra_Meny::SLUG, 'AI-sök', 'AI-sök', 'manage_options', 'cvai', 'cvai_admin_page' );
	}
);

// Kortet på översiktssidan Cykla&Vandra.
add_filter(
	'cyklavandra_verktyg',
	function ( $verktyg ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $verktyg;
		}
		$verktyg[] = array(
			'titel'       => 'AI-sök',
			'beskrivning' => 'Fritextsökning med AI bland resorna: inställningar, extraregler, sökhistorik och resekatalog.',
			'url'         => admin_url( 'admin.php?page=cvai' ),
			'version'     => CVAI_VERSION,
			'ikon'        => plugins_url( 'assets/icon.svg', CVAI_FILE ),
		);
		return $verktyg;
	}
);

// Gamla adressen (Inställningar → AI-sök) skickas vidare till den nya. Måste ske i admin_menu:
// WordPress stoppar okända sidor med "ingen behörighet" innan admin_init körs.
add_action(
	'admin_menu',
	function () {
		global $pagenow;
		if ( 'options-general.php' === $pagenow && isset( $_GET['page'] ) && 'cvai' === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( admin_url( 'admin.php?page=cvai' ) );
			exit;
		}
		// Jämförelsen var en egen sida i menyn före 1.14.0, nu en flik.
		if ( 'admin.php' === $pagenow && isset( $_GET['page'] ) && 'cvai-jamfor' === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( admin_url( 'admin.php?page=cvai&tab=jamfor' ) );
			exit;
		}
	},
	999
);

add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		if ( 'settings_page_cvai' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_add_inline_script( 'wp-color-picker', 'jQuery(function($){$(".cvai-color").wpColorPicker();});' );
	}
);

add_action(
	'admin_init',
	function () {
		register_setting(
			'cvai',
			'cvai_options',
			array(
				'sanitize_callback' => 'cvai_sanitize_options',
			)
		);
	}
);

function cvai_sanitize_options( $in ) {
	$old = wp_parse_args( get_option( 'cvai_options', array() ), cvai_defaults() );
	$out = $old;
	if ( isset( $in['api_key'] ) && '' !== trim( $in['api_key'] ) && false === strpos( $in['api_key'], '•' ) ) {
		$out['api_key'] = sanitize_text_field( $in['api_key'] );
	}
	$out['model']          = sanitize_text_field( $in['model'] ?? $old['model'] );
	$out['trip_tags']      = sanitize_text_field( $in['trip_tags'] ?? $old['trip_tags'] );
	$out['include_events'] = empty( $in['include_events'] ) ? 0 : 1;
	$out['include_dests']  = empty( $in['include_dests'] ) ? 0 : 1;
	$out['catalog_mode']   = in_array( $in['catalog_mode'] ?? '', array( 'full', 'slim' ), true ) ? $in['catalog_mode'] : 'full';
	$out['prefilter']      = empty( $in['prefilter'] ) ? 0 : 1;
	$out['cache_ttl']      = in_array( $in['cache_ttl'] ?? '', array( 'off', '5m', '1h' ), true ) ? $in['cache_ttl'] : '5m';
	$out['dest_parent']    = trim( preg_replace( '#[^\p{L}\p{N}/_-]+#u', '', (string) ( $in['dest_parent'] ?? $old['dest_parent'] ?? '' ) ), '/' );
	$out['log_enabled']    = empty( $in['log_enabled'] ) ? 0 : 1;
	$out['log_months']     = max( 0, min( 120, (int) ( $in['log_months'] ?? 12 ) ) );
	$out['kr_per_usd']     = max( 0.01, min( 1000, (float) str_replace( ',', '.', (string) ( $in['kr_per_usd'] ?? $old['kr_per_usd'] ) ) ) );
	$out['rate_per_hour']  = max( 1, (int) ( $in['rate_per_hour'] ?? 20 ) );
	$out['daily_cap']      = max( 1, (int) ( $in['daily_cap'] ?? 500 ) );
	$out['examples']       = sanitize_textarea_field( $in['examples'] ?? '' );
	$out['texts_by_lang'] = array();
	foreach ( (array) ( $in['texts_by_lang'] ?? array() ) as $l => $texts ) {
		$l = cvai_norm_lang( sanitize_key( $l ) );
		foreach ( cvai_editable_strings() as $key => $desc ) {
			$v = trim( sanitize_text_field( (string) ( $texts[ $key ] ?? '' ) ) );
			// Samma som den inbyggda texten sparas inte, så att framtida ändringar i pluginen slår igenom.
			if ( '' !== $v && cvai_builtin_string( $key, $l ) !== $v ) {
				$out['texts_by_lang'][ $l ][ $key ] = $v;
			}
		}
	}
	$out['examples_by_lang'] = array();
	foreach ( (array) ( $in['examples_by_lang'] ?? array() ) as $l => $txt ) {
		$out['examples_by_lang'][ sanitize_key( $l ) ] = sanitize_textarea_field( (string) $txt );
	}
	$out['extra_rules']    = sanitize_textarea_field( $in['extra_rules'] ?? '' );
	$out['max_hits']       = max( 1, min( 8, (int) ( $in['max_hits'] ?? 4 ) ) );
	$out['max_alts']       = max( 0, min( 6, (int) ( $in['max_alts'] ?? 2 ) ) );
	$out['radius']         = max( 0, min( 40, (int) ( $in['radius'] ?? 14 ) ) );
	$out['show_images']    = empty( $in['show_images'] ) ? 0 : 1;
	foreach ( array_keys( cvai_color_keys() ) as $ck ) {
		$c          = sanitize_hex_color( (string) ( $in[ $ck ] ?? '' ) );
		$out[ $ck ] = $c ? $c : cvai_defaults()[ $ck ];
	}
	cvai_flush_catalog();
	return $out;
}

function cvai_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	global $wpdb;

	$langs = cvai_active_langs();

	if ( isset( $_POST['cvai_renew_key'] ) && check_admin_referer( 'cvai_renew_key' ) ) {
		cvai_export_key( true );
		echo '<div class="notice notice-success"><p>Ny exportnyckel skapad. Den gamla fungerar inte längre.</p></div>';
	}

	if ( isset( $_POST['cvai_rebuild'] ) && check_admin_referer( 'cvai_rebuild' ) ) {
		cvai_flush_catalog();
		foreach ( array_keys( $langs ) as $l ) {
			cvai_get_catalog( $l, true );
		}
		echo '<div class="notice notice-success"><p>Resekatalogen är ombyggd för alla språk.</p></div>';
	}

	$preview_lang = isset( $_GET['cvai_lang'] ) ? sanitize_key( wp_unslash( $_GET['cvai_lang'] ) ) : cvai_default_lang();
	if ( ! isset( $langs[ $preview_lang ] ) ) {
		$preview_lang = key( $langs );
	}

	$tab      = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'sokningar';
	if ( ! in_array( $tab, array( 'sokningar', 'installningar', 'jamfor', 'bevakningar' ), true ) ) {
		$tab = 'sokningar';
	}
	$o        = wp_parse_args( get_option( 'cvai_options', array() ), cvai_defaults() );
	$has_key  = (bool) cvai_opt( 'api_key' );
	$from_cfg = defined( 'CVAI_API_KEY' ) && CVAI_API_KEY;
	$table    = $wpdb->prefix . 'cvai_log';
	$sprak    = isset( $_GET['sprak'] ) ? sanitize_key( wp_unslash( $_GET['sprak'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	$log_lang = 'sokningar' === $tab ? array_values( array_filter( (array) $wpdb->get_col( "SELECT DISTINCT lang FROM $table ORDER BY lang" ) ) ) : array(); // phpcs:ignore -- gamla rader utan språk hoppas över
	if ( 'sokningar' !== $tab ) {
		$rows = array();
	} elseif ( $sprak ) {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE lang = %s ORDER BY id DESC LIMIT 200", $sprak ) ); // phpcs:ignore
	} else {
		$rows = $wpdb->get_results( "SELECT * FROM $table ORDER BY id DESC LIMIT 200" ); // phpcs:ignore
	}
	$today    = (int) get_transient( 'cvai_day_' . current_time( 'Ymd' ) );
	$catalogs = array();
	if ( ! in_array( $tab, array( 'jamfor', 'bevakningar' ), true ) ) {
		foreach ( array_keys( $langs ) as $l ) {
			$catalogs[ $l ] = cvai_get_catalog( $l );
		}
	}
	?>
	<div class="wrap">
		<h1>AI-sök</h1>
		<?php settings_errors(); // "Inställningarna sparades" visas inte automatiskt utanför menyn Inställningar. ?>
		<nav class="nav-tab-wrapper" style="margin-bottom:12px">
			<?php
			$w_groups = cvai_watch_groups();
			$w_match  = count( array_filter( $w_groups, function ( $g ) { return ! empty( $g['matches'] ); } ) );
			$w_count  = array_sum( array_map( function ( $g ) { return count( $g['rows'] ); }, $w_groups ) );
			?>
			<?php foreach ( array( 'sokningar' => 'Sökningar', 'bevakningar' => 'Bevakningar' . ( $w_count ? ' (' . $w_count . ')' : '' ), 'installningar' => 'Inställningar', 'jamfor' => 'Jämför upplägg' ) as $t => $namn ) : ?>
				<a class="nav-tab <?php echo $t === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'sokningar' === $t ? 'admin.php?page=cvai' : 'admin.php?page=cvai&tab=' . $t ) ); ?>"><?php echo esc_html( $namn ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php if ( $w_match && 'bevakningar' !== $tab ) : ?>
			<div class="notice notice-info inline"><p><?php echo esc_html( $w_match . ( 1 === $w_match ? ' område' : ' områden' ) . ' med bevakningar har nu resor som matchar.' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=cvai&tab=bevakningar' ) ); ?>">Visa bevakningar</a></p></div>
		<?php endif; ?>
		<?php if ( 'jamfor' === $tab ) : ?>
			<?php cvai_compare_page(); ?>
		<?php elseif ( 'bevakningar' === $tab ) : ?>
			<?php cvai_watch_page( $w_groups ); ?>
		<?php elseif ( 'installningar' === $tab ) : ?>
		<p>Lägg shortcoden <code>[cv_ai_sok]</code> på startsidan i varje språk (t.ex. i ett Avada Text Block). Rubrik och ingress skriver du själv ovanför. Sökrutan, knappar och resultat visas automatiskt på sidans språk.</p>
		<p>Valfria attribut: <code>platshallare="…"</code>, <code>knapp="…"</code>, <code>exempel="nej"</code>, <code>exempelfragor="Fråga 1|Fråga 2|Fråga 3"</code> (egna exempel för just den sidan – praktiskt per språk).</p>

		<h2>Status</h2>
		<ul>
			<li><strong>API-nyckel:</strong> <?php echo $has_key ? ( $from_cfg ? 'satt i wp-config.php ✔' : 'sparad ✔' ) : '<span style="color:#b32d2e">saknas</span>'; ?></li>
			<li><strong>WPML:</strong> <?php echo cvai_has_wpml() ? 'aktivt ✔ – en katalog per språk' : 'inte aktivt – en katalog'; ?></li>
			<li><strong>Sökningar i dag:</strong> <?php echo (int) $today; ?> av max <?php echo (int) $o['daily_cap']; ?></li>
		</ul>
		<table class="widefat" style="max-width:700px">
			<thead><tr><th>Språk</th><th>Resor</th><th>Guidade avgångar</th><th>Destinationer</th><th>Storlek</th><th>Byggd</th></tr></thead>
			<tbody>
			<?php foreach ( $catalogs as $l => $c ) : ?>
				<tr>
					<td><?php echo esc_html( $langs[ $l ] . ' (' . $l . ')' ); ?></td>
					<td><?php echo (int) $c['count']; ?></td>
					<td><?php echo (int) $c['events']; ?></td>
					<td><?php echo count( (array) ( $c['dests'] ?? array() ) ); ?></td>
					<td>ca <?php echo esc_html( number_format_i18n( mb_strlen( $c['text'] ) / 4 ) ); ?> tokens</td>
					<td><?php echo esc_html( $c['built'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<form method="post" style="margin-top:10px"><?php wp_nonce_field( 'cvai_rebuild' ); ?><button class="button" name="cvai_rebuild" value="1">Bygg om resekatalogen nu</button></form>

		<h2>Inställningar</h2>
		<?php
		$sub = isset( $_GET['sub'] ) ? sanitize_key( wp_unslash( $_GET['sub'] ) ) : 'allmant'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'allmant' !== $sub && ! isset( $langs[ $sub ] ) ) {
			$sub = 'allmant';
		}
		?>
		<form method="post" action="options.php" id="cvai-settings">
			<?php settings_fields( 'cvai' ); ?>
			<nav class="nav-tab-wrapper cvai-subtabs">
				<a href="#" class="nav-tab <?php echo 'allmant' === $sub ? 'nav-tab-active' : ''; ?>" data-sub="allmant">Allmänt</a>
				<?php foreach ( $langs as $l => $lname ) : ?>
					<a href="#" class="nav-tab <?php echo $l === $sub ? 'nav-tab-active' : ''; ?>" data-sub="<?php echo esc_attr( $l ); ?>"><?php echo esc_html( $lname ); ?></a>
				<?php endforeach; ?>
			</nav>
			<div class="cvai-sub" data-sub="allmant" <?php echo 'allmant' === $sub ? '' : 'hidden'; ?>>
			<table class="form-table">
				<tr><th>Anthropic API-nyckel</th><td>
					<?php if ( $from_cfg ) : ?>
						<em>Sätts i wp-config.php via <code>CVAI_API_KEY</code>.</em>
					<?php else : ?>
						<input type="password" class="regular-text" name="cvai_options[api_key]" value="<?php echo $o['api_key'] ? '••••••••' : ''; ?>" autocomplete="off">
						<p class="description">Säkrast är att i stället lägga <code>define( 'CVAI_API_KEY', 'sk-ant-…' );</code> i wp-config.php.</p>
					<?php endif; ?>
				</td></tr>
				<tr><th>Modell</th><td><input class="regular-text" name="cvai_options[model]" value="<?php echo esc_attr( $o['model'] ); ?>"><p class="description">Standard: <code>claude-sonnet-5-5</code> (följer reglerna bra, ca 0,20–1,20 kr per sökning). <code>claude-haiku-5-5</code> är billigast men följer extraregler sämre. <code>claude-opus-5-5</code> är dyrast och långsammast.</p></td></tr>
				<tr><th>Taggar som markerar en resa</th><td><input class="regular-text" name="cvai_options[trip_tags]" value="<?php echo esc_attr( $o['trip_tags'] ); ?>"><p class="description">Kommaseparerat, på huvudspråket. Översatta taggar i WPML hittas automatiskt. Vanliga varianter (guidet, selvguidet, guided, self-guided m.fl.) känns också igen. Lägg till fler namn här om ett språk använder andra ord.</p></td></tr>
				<tr><th>Guidade avgångar</th><td><label><input type="checkbox" name="cvai_options[include_events]" value="1" <?php checked( $o['include_events'] ); ?>> Ta med kommande evenemang från The Events Calendar</label></td></tr>
				<tr><th>Destinationssidor</th><td><label><input type="checkbox" name="cvai_options[include_dests]" value="1" <?php checked( $o['include_dests'] ); ?>> Visa destinationssidor längst ner när kunden nämner en plats</label><br>
					<input class="regular-text" name="cvai_options[dest_parent]" value="<?php echo esc_attr( $o['dest_parent'] ); ?>"><p class="description">Sökväg till sidan vars undersidor är destinationer, på huvudspråket (t.ex. <code>information/hitta-resa/destinationer</code>). Översättningarna hittas via WPML.</p></td></tr>
				<tr><th>Katalog till AI:n</th><td>
					<select name="cvai_options[catalog_mode]">
						<option value="full" <?php selected( $o['catalog_mode'], 'full' ); ?>>Hela texten per resa (som tidigare)</option>
						<option value="slim" <?php selected( $o['catalog_mode'], 'slim' ); ?>>Bantad: faktarad + kort beskrivning (ca hälften så många tokens)</option>
					</select><br>
					<label><input type="checkbox" name="cvai_options[prefilter]" value="1" <?php checked( $o['prefilter'] ); ?>> Förfiltrera: skicka bara resor med rätt aktivitet och land (gäller bantad katalog; gravel = bara resor med taggen gravel)</label><br>
					Prompt-cachning: <select name="cvai_options[cache_ttl]">
						<option value="off" <?php selected( $o['cache_ttl'], 'off' ); ?>>Av</option>
						<option value="5m" <?php selected( $o['cache_ttl'], '5m' ); ?>>5 minuter</option>
						<option value="1h" <?php selected( $o['cache_ttl'], '1h' ); ?>>1 timme</option>
					</select>
					<p class="description">Cachning lönar sig bara om nästa sökning kommer inom cachetiden; annars kostar första anropet 25 % (5 min) eller 100 % (1 timme) extra.</p></td></tr>
				<tr><th>Max sökningar per besökare/timme</th><td><input type="number" min="1" name="cvai_options[rate_per_hour]" value="<?php echo (int) $o['rate_per_hour']; ?>"></td></tr>
				<tr><th>Max sökningar per dygn (totalt)</th><td><input type="number" min="1" name="cvai_options[daily_cap]" value="<?php echo (int) $o['daily_cap']; ?>"><p class="description">Kostnadsspärr för alla språk tillsammans.</p></td></tr>
				<tr><th>Extra regler till AI:n</th><td><textarea class="large-text" rows="4" name="cvai_options[extra_rules]"><?php echo esc_textarea( $o['extra_rules'] ); ?></textarea><p class="description">Gäller alla språk. T.ex. "Lyft gärna fram tågresor för kunder som vill undvika flyg."</p></td></tr>
				<tr><th>Sökhistorik</th><td><label><input type="checkbox" name="cvai_options[log_enabled]" value="1" <?php checked( $o['log_enabled'] ); ?>> Spara sökningar (utan IP-adress)</label><br>
					Rensa sökningar äldre än <input type="number" min="0" max="120" style="width:5em" name="cvai_options[log_months]" value="<?php echo (int) $o['log_months']; ?>"> månader <span class="description">(0 = spara för alltid)</span><br>
					Växelkurs för kostnaden: <input type="number" step="0.01" min="0.01" style="width:6em" name="cvai_options[kr_per_usd]" value="<?php echo esc_attr( $o['kr_per_usd'] ); ?>"> kr per dollar</td></tr>
			</table>

			<h2>Antal svar</h2>
			<table class="form-table">
				<tr><th>Max antal träffar</th><td><input type="number" min="1" max="8" name="cvai_options[max_hits]" value="<?php echo (int) $o['max_hits']; ?>"><p class="description">Rubriken "Bäst för er". 1–8.</p></td></tr>
				<tr><th>Max antal alternativ</th><td><input type="number" min="0" max="6" name="cvai_options[max_alts]" value="<?php echo (int) $o['max_alts']; ?>"><p class="description">Rubriken "Kan också passa". 0 = visa inga alternativ.</p></td></tr>
			</table>

			<h2>Utseende</h2>
			<table class="form-table">
				<?php foreach ( cvai_color_keys() as $ck => $info ) : ?>
					<tr><th><?php echo esc_html( $info[0] ); ?></th><td>
						<input type="text" class="cvai-color" name="cvai_options[<?php echo esc_attr( $ck ); ?>]" value="<?php echo esc_attr( $o[ $ck ] ); ?>" data-default-color="<?php echo esc_attr( cvai_defaults()[ $ck ] ); ?>">
						<?php if ( $info[1] ) : ?><p class="description"><?php echo esc_html( $info[1] ); ?></p><?php endif; ?>
					</td></tr>
				<?php endforeach; ?>
				<tr><th>Hörnradie</th><td><input type="number" min="0" max="40" name="cvai_options[radius]" value="<?php echo (int) $o['radius']; ?>"> px <p class="description">0 = raka hörn.</p></td></tr>
				<tr><th>Bilder i resultaten</th><td><label><input type="checkbox" name="cvai_options[show_images]" value="1" <?php checked( $o['show_images'] ); ?>> Visa resans utvalda bild</label></td></tr>
			</table>
			</div>
			<?php foreach ( $langs as $l => $lname ) : ?>
				<?php
				$is_def = ! cvai_has_wpml() || $l === cvai_default_lang();
				$own    = (array) ( $o['texts_by_lang'][ cvai_norm_lang( $l ) ] ?? array() );
				?>
				<div class="cvai-sub" data-sub="<?php echo esc_attr( $l ); ?>" <?php echo $l === $sub ? '' : 'hidden'; ?>>
					<p>Texter i sökrutan och resultaten på <?php echo esc_html( mb_strtolower( $lname ) ); ?>. Lämna ett fält tomt för att använda den inbyggda texten, som visas i grått. Shortcodens attribut <code>platshallare</code> och <code>knapp</code> går före.</p>
					<table class="form-table">
						<tr><th>Exempelfrågor</th><td>
							<textarea class="large-text" rows="4" placeholder="<?php echo esc_attr( cvai_builtin_string( 'examples', $l ) ); ?>"
								name="<?php echo $is_def ? 'cvai_options[examples]' : 'cvai_options[examples_by_lang][' . esc_attr( $l ) . ']'; ?>"><?php
								echo esc_textarea( $is_def ? $o['examples'] : ( $o['examples_by_lang'][ $l ] ?? '' ) );
							?></textarea>
							<p class="description">En fråga per rad. Blir knappar under sökrutan.</p></td></tr>
						<?php foreach ( cvai_editable_strings() as $key => $desc ) : ?>
							<tr><th><?php echo esc_html( $desc ); ?></th><td>
								<input type="text" class="large-text" name="cvai_options[texts_by_lang][<?php echo esc_attr( $l ); ?>][<?php echo esc_attr( $key ); ?>]"
									value="<?php echo esc_attr( $own[ $key ] ?? '' ); ?>" placeholder="<?php echo esc_attr( cvai_builtin_string( $key, $l ) ); ?>">
							</td></tr>
						<?php endforeach; ?>
					</table>
				</div>
			<?php endforeach; ?>
			<?php submit_button(); ?>
		</form>
		<script>
		(function(){
			var form=document.getElementById('cvai-settings'); if(!form) return;
			var ref=form.querySelector('input[name="_wp_http_referer"]');
			form.querySelectorAll('.cvai-subtabs .nav-tab').forEach(function(a){
				a.addEventListener('click',function(e){
					e.preventDefault(); var sub=a.getAttribute('data-sub');
					form.querySelectorAll('.cvai-subtabs .nav-tab').forEach(function(b){b.classList.toggle('nav-tab-active',b===a);});
					form.querySelectorAll('.cvai-sub').forEach(function(d){d.hidden=d.getAttribute('data-sub')!==sub;});
					// Efter Spara: tillbaka till samma underflik.
					var u=new URL(location.href); u.searchParams.set('sub',sub); history.replaceState(null,'',u);
					if(ref){var r=new URL(ref.value,location.origin); r.searchParams.set('sub',sub); ref.value=r.pathname+r.search;}
				});
			});
		})();
		</script>
		<?php else : ?>

		<h2>Export för analys</h2>
		<p>Sökhistoriken kan hämtas som JSON eller CSV, t.ex. av en schemalagd uppgift. E-postadresser och telefonnummer i frågorna maskeras.</p>
		<table class="form-table">
			<tr><th>Adress</th><td><code><?php echo esc_html( rest_url( 'cvai/v1/historik' ) ); ?>?fran=ÅÅÅÅ-MM-DD&amp;till=ÅÅÅÅ-MM-DD&amp;format=json|csv</code><p class="description">Utan datum: de senaste 7 dagarna. Max 5 000 sökningar per hämtning.</p></td></tr>
			<tr><th>Nyckel</th><td><input type="text" class="regular-text code" readonly onclick="this.select()" value="<?php echo esc_attr( cvai_export_key() ); ?>">
				<p class="description">Skickas som <code>Authorization: Bearer &lt;nyckel&gt;</code> (eller <code>X-Cvai-Key: &lt;nyckel&gt;</code>). Dela den bara med den som ska hämta historiken.</p>
				<form method="post" style="margin-top:6px"><?php wp_nonce_field( 'cvai_renew_key' ); ?><button class="button" name="cvai_renew_key" value="1" onclick="return confirm('Skapa ny nyckel? Den gamla slutar fungera.')">Byt nyckel</button></form></td></tr>
		</table>

		<h2>Senaste sökningarna</h2>
		<?php $kr_sum = 0; ?>
		<p>Här ser du vad kunderna faktiskt efterfrågar – och vad de inte hittar (status <em>no_hits</em>). Resorna är länkar till sidan kunden såg, med det svenska namnet.</p>
		<?php if ( count( $log_lang ) > 1 ) : ?>
			<form method="get" style="margin:0 0 10px">
				<input type="hidden" name="page" value="cvai">
				<label>Språk: <select name="sprak" onchange="this.form.submit()">
					<option value="">Alla</option>
					<?php foreach ( $log_lang as $ll ) : ?>
						<option value="<?php echo esc_attr( $ll ); ?>" <?php selected( $sprak, $ll ); ?>><?php echo esc_html( ucfirst( cvai_lang_name( $ll ) ) ); ?></option>
					<?php endforeach; ?>
				</select></label>
				<noscript><button class="button">Visa</button></noscript>
			</form>
		<?php endif; ?>
		<table class="widefat striped">
			<thead><tr><th style="width:130px">Tid</th><th style="width:50px">Språk</th><th style="width:95px" title="Anonym kod per besökare och månad (inte IP-adress)">Besökare</th><th>Sökning</th><th>Tolkning</th><th>Träffar</th><th>Klick</th><th style="width:70px">ms</th><th style="width:80px" title="Vad anropet till Anthropic kostade. &quot;ca&quot; = uppskattat (äldre sökningar utan sparad kostnad).">Kostnad</th><th style="width:80px">Status</th></tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="10">Inga sökningar ännu.</td></tr>
			<?php endif; ?>
			<?php foreach ( (array) $rows as $r ) : ?>
				<?php
				$rl     = $r->lang ?? '';
				$cards  = isset( $catalogs[ $rl ] ) ? array_merge( $catalogs[ $rl ]['cards'], (array) ( $catalogs[ $rl ]['dests'] ?? array() ) ) : array();
				$interp = json_decode( (string) $r->interpretation, true );
				list( $kr, $exakt ) = cvai_row_cost_kr( $r, $interp );
				if ( null !== $kr ) {
					$kr_sum += $kr;
				}
				$visa = is_array( $interp ) ? array_diff_key( $interp, array_flip( array( 'usd', 'modell', 'fraga_sv', 'bevakning' ) ) ) : array();
				$fsv  = is_array( $interp ) ? (string) ( $interp['fraga_sv'] ?? '' ) : '';
				?>
				<tr>
					<td><?php echo esc_html( $r->created ); ?></td>
					<td><?php echo esc_html( $rl ); ?></td>
					<td><code><?php echo esc_html( $r->visitor ?? '' ); ?></code></td>
					<td><?php echo esc_html( $r->query ); ?><?php echo is_array( $interp ) && 'exempelknapp' === ( $interp['kalla'] ?? '' ) ? ' <em style="color:#646970">(exempelknapp)</em>' : ''; ?><?php echo is_array( $interp ) && ! empty( $interp['intern'] ) ? ' <em style="color:#646970">(intern)</em>' : ''; ?><?php echo is_array( $interp ) && ! empty( $interp['bevakning'] ) ? ' <em style="color:#2271b1">(bevakning)</em>' : ''; ?>
						<?php if ( '' !== $fsv ) : ?>
							<div style="color:#646970;font-style:italic;margin-top:4px" title="Översatt av AI:n">Svenska: <?php echo esc_html( $fsv ); ?></div>
						<?php elseif ( ! in_array( cvai_norm_lang( $rl ), array( 'sv', 'nb', 'en' ), true ) ) : ?>
							<div style="margin-top:4px"><a href="<?php echo esc_url( 'https://translate.google.com/?sl=auto&tl=sv&op=translate&text=' . rawurlencode( $r->query ) ); ?>" target="_blank" rel="noopener noreferrer">Översätt</a></div>
						<?php endif; ?></td>
					<td><?php echo esc_html( implode( ' · ', $visa ) ); ?></td>
					<td><?php echo implode( ', ', array_map( function ( $id ) use ( $cards ) { return cvai_admin_trip_link( $id, $cards ); }, array_filter( explode( ',', (string) $r->hits ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
					<td><?php
					$del_names = array( 'best' => 'bäst', 'also' => 'alternativ', 'dest' => 'destination' );
					echo implode( ', ', array_map( function ( $c ) use ( $cards, $del_names ) { // phpcs:ignore WordPress.Security.EscapeOutput
						$p = explode( ':', $c );
						return cvai_admin_trip_link( $p[0], $cards ) . ' (' . esc_html( $del_names[ $p[1] ?? '' ] ?? ( $p[1] ?? '' ) ) . ')';
					}, array_filter( explode( ',', (string) ( $r->clicks ?? '' ) ) ) ) );
					?></td>
					<td><?php echo (int) $r->ms; ?></td>
					<td style="white-space:nowrap"><?php echo null === $kr ? '–' : esc_html( ( $exakt ? '' : 'ca ' ) . number_format_i18n( $kr, 2 ) . ' kr' ); ?></td>
					<td><?php echo esc_html( $r->status ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
			<?php if ( $rows ) : ?>
				<tfoot><tr><th colspan="8" style="text-align:right">Summa för de <?php echo count( $rows ); ?> sökningarna ovan</th><th style="white-space:nowrap"><?php echo esc_html( number_format_i18n( $kr_sum, 2 ) ); ?> kr</th><th></th></tr></tfoot>
			<?php endif; ?>
		</table>
		<p class="description">Kostnaden räknas med Anthropics listpriser och <?php echo esc_html( number_format_i18n( (float) cvai_opt( 'kr_per_usd' ), 2 ) ); ?> kr per dollar (ändras under Sökhistorik på fliken Inställningar). Sökningar från före version 1.12.0 är uppskattade utan cachning.</p>

		<h2>Förhandsgranska katalogen</h2>
		<p>Så här ser resedatan ut som AI:n får läsa. Saknas nivå eller månad här, saknas den också för sökningen.</p>
		<p>
		<?php foreach ( $langs as $l => $name ) : ?>
			<a class="button <?php echo $l === $preview_lang ? 'button-primary' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'cvai_lang', $l ) ); ?>"><?php echo esc_html( $name ); ?></a>
		<?php endforeach; ?>
		</p>
		<textarea class="large-text code" rows="14" readonly><?php echo esc_textarea( mb_substr( $catalogs[ $preview_lang ]['text'], 0, 30000 ) ); ?></textarea>
		<?php endif; ?>
	</div>
	<?php
}

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=cvai' ) ) . '">Inställningar</a>' );
		return $links;
	}
);
