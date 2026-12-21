<?php
/**
 * The Dispatch theme: the screens a person uses to see what the agents are doing. Every page is behind the login
 * (the plugin's Private site setting) and reads through the Dispatch plugin's service layer, as the agents do.
 *
 *   /                      the projects
 *   /p/APP/                the board of epics (DSP-72); /p/APP/?view=all every story at once, the flat board
 *   /p/APP/e/22/           one epic's own board of stories; /p/APP/e/none/ the stories not in an epic yet
 *   /p/APP/docs/           the docs; /p/APP/docs/vision/ one doc
 *   /p/APP/notes/          the notes
 *   /p/APP/questions/      the questions for the owner, open first
 *   /p/APP/assets/         the files agents need the owner to fetch, in the owner's folders (DSP-159, DSP-243);
 *                          /p/APP/downloads/ is the same page
 *   /p/APP/core-memory/    the project's Dispatch core memory, the rules every agent must keep (DSP-167)
 *   /p/APP/presets/        its owner's core memory presets, to edit and add to the project (DSP-169)
 *   /s/APP-12/             one story with its timeline
 *   /memory/               a project's memories, shared by every agent on it, to review (DSP-87, DSP-173)
 *   /guide/                the guide for agents (also GET /wp-json/dispatch/v1/docs, and the get_guide tool)
 *   /setup/                leads to your Dispatch home in the back end, where computers are set up now (DSP-78)
 *
 * The login page wears the same look: login.php (DSP-74); so does the back end: admin.php and admin.css (DSP-79).
 */

namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

use Dispatch\Actor;
use Dispatch\Error;
use Dispatch\Service\Briefing;
use Dispatch\Service\Calibration;
use Dispatch\Service\Docs;
use Dispatch\Service\Notes;
use Dispatch\Service\Projects;
use Dispatch\Service\Releases;
use Dispatch\Service\Stories;
use Dispatch\Time;

const VERSION = '0.1.0';

/** Bumped when the routes change, so they are written again on the next page load. */
const ROUTES_VERSION = '15';

add_action( 'init', __NAMESPACE__ . '\\routes' );
add_filter( 'query_vars', fn( $v ) => array_merge( $v, array( 'dispatch_view', 'dispatch_project', 'dispatch_key', 'dispatch_slug' ) ) );
add_action( 'template_redirect', __NAMESPACE__ . '\\handle_post', 5 );
add_filter( 'template_include', __NAMESPACE__ . '\\template', 99 );
add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\\assets' );
add_action( 'after_setup_theme', __NAMESPACE__ . '\\setup' );

/** The tab title from WordPress, and the theme's translations from its languages folder. */
function setup(): void {
	add_theme_support( 'title-tag' );
	load_theme_textdomain( 'dispatch-theme', get_template_directory() . '/languages' );
}
add_filter( 'show_admin_bar', '__return_false' );

// The login page, lost and reset password, in Dispatch's look. wp-login.php loads this file too, as it loads every
// active theme's functions.php.
require __DIR__ . '/login.php';

// The back end in the same look (DSP-79): the stylesheet, the bar and the footer. The back end loads this file too.
require __DIR__ . '/admin.php';

/** The stylesheet, and the script every change goes through, with what it needs to call the abilities. */
function assets(): void {
	wp_enqueue_style( 'dispatch', get_stylesheet_uri(), array(), asset_version( '/style.css' ) );
	wp_enqueue_script( 'dispatch', get_template_directory_uri() . '/assets/js/dispatch.js', array( 'wp-i18n' ), asset_version( '/assets/js/dispatch.js' ), array( 'in_footer' => true ) );
	wp_set_script_translations( 'dispatch', 'dispatch-theme', get_template_directory() . '/languages' );
	wp_add_inline_script( 'dispatch', 'window.DISPATCH = ' . wp_json_encode( script_config() ) . ';', 'before' );
}

/** A theme file's version: its change time, so a phone's cache picks up a new stylesheet or script on the next load. */
function asset_version( string $file ): string {
	return (string) ( @filemtime( get_template_directory() . $file ) ?: VERSION );
}

/** What the script needs: where the abilities are, the REST nonce, and whether to offer the owner's override. */
function script_config(): array {
	return array(
		'root'    => esc_url_raw( rest_url() ),
		'nonce'   => wp_create_nonce( 'wp_rest' ),
		'isOwner' => current_user_can( \Dispatch\Roles::MANAGE ),
	);
}

function routes(): void {
	$p = '([A-Za-z][A-Za-z0-9]{1,9})';
	add_rewrite_rule( "^p/$p/?$", 'index.php?dispatch_view=board&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/e/([0-9]+|none)/?$", 'index.php?dispatch_view=epic&dispatch_project=$matches[1]&dispatch_slug=$matches[2]', 'top' );
	add_rewrite_rule( "^p/$p/notes/?$", 'index.php?dispatch_view=notes&dispatch_project=$matches[1]', 'top' );
	// Records (DSP-252): the list, and one by its number; the old Experiments address is the same list. A tracking
	// project's front page is its records (DSP-253), and its board is at /stories/.
	add_rewrite_rule( "^p/$p/(?:records|experiments)/?$", 'index.php?dispatch_view=records&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/records/[A-Za-z]?([0-9]+)/?$", 'index.php?dispatch_view=record&dispatch_project=$matches[1]&dispatch_slug=$matches[2]', 'top' );
	add_rewrite_rule( "^p/$p/stories/?$", 'index.php?dispatch_view=stories&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/transcripts/?$", 'index.php?dispatch_view=transcripts&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/transcripts/([0-9]+)/?$", 'index.php?dispatch_view=transcript&dispatch_project=$matches[1]&dispatch_slug=$matches[2]', 'top' );
	add_rewrite_rule( "^p/$p/questions/?$", 'index.php?dispatch_view=questions&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/calibration/?$", 'index.php?dispatch_view=calibration&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/ideas/?$", 'index.php?dispatch_view=ideas&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/(?:assets|downloads)/?$", 'index.php?dispatch_view=assets&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/core-memory/?$", 'index.php?dispatch_view=core_memory&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/presets/?$", 'index.php?dispatch_view=presets&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/releases/?$", 'index.php?dispatch_view=releases&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/docs/?$", 'index.php?dispatch_view=docs&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/docs/([a-z0-9-]+)/?$", 'index.php?dispatch_view=doc&dispatch_project=$matches[1]&dispatch_slug=$matches[2]', 'top' );
	add_rewrite_rule( '^a/([0-9]+)/?$', 'index.php?dispatch_view=attachment&dispatch_slug=$matches[1]', 'top' );
	add_rewrite_rule( "^s/($p-[0-9]+)/?$", 'index.php?dispatch_view=story&dispatch_key=$matches[1]', 'top' );
	add_rewrite_rule( '^guide/?$', 'index.php?dispatch_view=guide', 'top' );
	add_rewrite_rule( '^memory/?$', 'index.php?dispatch_view=memory', 'top' );
	add_rewrite_rule( '^setup/?$', 'index.php?dispatch_view=setup', 'top' );
	add_rewrite_rule( '^oauth/authorize/?$', 'index.php?dispatch_view=authorize', 'top' );
	if ( get_option( 'dispatch_theme_routes' ) !== ROUTES_VERSION ) {
		flush_rewrite_rules( false );
		update_option( 'dispatch_theme_routes', ROUTES_VERSION );
	}
}

/** Which screen this request is for: [view, args]. The front page is the projects. */
function route(): array {
	$view = get_query_var( 'dispatch_view' );
	if ( $view ) {
		return array( $view, array(
			'project' => strtoupper( (string) get_query_var( 'dispatch_project' ) ),
			'key'     => strtoupper( (string) get_query_var( 'dispatch_key' ) ),
			'slug'    => (string) get_query_var( 'dispatch_slug' ),
			'view'    => isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '',
		) );
	}
	return is_front_page() || is_home() ? array( 'projects', array() ) : array( 'missing', array() );
}

/**
 * The board's area filter (DSP-26): ?area=NAME, in the project's own spelling; '' for every area. One the project
 * doesn't list is refused like any other wrong address.
 */
function board_area( array $project ): string {
	$given = isset( $_GET['area'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['area'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a filter
	return '' === $given ? '' : Projects::known_areas( array( 'pkey' => $project['key'], 'areas' => implode( "\n", $project['areas'] ) ), $given )[0];
}

/** The stories in this area, or all of them when $area is ''. */
function in_area( array $stories, string $area ): array {
	return '' === $area ? $stories : array_values( array_filter( $stories, fn( $s ) => in_array( $area, $s['areas'], true ) ) );
}

/**
 * The board's release filter (DSP-41): ?release=NAME shows the stories in that release, as [name, keys]; ['', null]
 * for every story. A release with no story in it is refused like any other wrong address.
 */
function board_release( string $project ): array {
	$given = isset( $_GET['release'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['release'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a filter
	if ( '' === $given ) {
		return array( '', null );
	}
	$r = Releases::get( Actor::current(), $project, $given );
	return array( $r['name'], array_column( $r['stories'], 'key' ) );
}

/** The stories in the release ($keys from board_release), or all of them when $keys is null. */
function in_release( array $stories, ?array $keys ): array {
	return null === $keys ? $stories : array_values( array_filter( $stories, fn( $s ) => in_array( $s['key'], $keys, true ) ) );
}

function template( $template ) {
	return __DIR__ . '/templates/page.php';
}

/**
 * The data for one screen, from the service layer. A refusal (no such project, no such story) becomes an 'error'
 * screen with the service's message.
 */
function screen( string $view, array $args ): array {
	try {
		$actor = Actor::current();
		switch ( $view ) {
			case 'projects':
				$listed = Projects::list( $actor );
				$mine   = array_values( array_filter( $listed, fn( $p ) => empty( $p['friend'] ) ) );
				$others = Projects::others( $actor );
				// Friends' shared projects (DSP-230), by friend, read only.
				$by_friend = array();
				foreach ( $listed as $p ) {
					if ( ! empty( $p['friend'] ) ) {
						$by_friend[ $p['friend'] ][] = $p;
					}
				}
				// Each card's Ideas link says how many are left to sort (DSP-162).
				$left   = \Dispatch\Service\Ideas::left_for( array_column( array_merge( $listed, $others ), 'key' ) );
				return array( 'view' => 'projects', 'title' => __( 'Projects', 'dispatch-theme' ), 'projects' => $mine, 'others' => $others, 'by_friend' => $by_friend, 'friends' => \Dispatch\Service\Friends::of( $actor ), 'ideas_left' => $left, 'has_keys' => (bool) \Dispatch\AgentKeys::list( $actor->user_id ) );
			case 'board':
				if ( (int) Projects::row( $actor, $args['project'] )['tracking'] && '' === $args['view'] && ! isset( $_GET['needs_part'] ) && ! isset( $_GET['epic_part'] ) && ! isset( $_GET['every_part'] ) && ! isset( $_GET['area'] ) && ! isset( $_GET['release'] ) && ! isset( $_GET['need'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- DSP-253: a tracking project opens on its records
					return records_screen( $actor, $args['project'] );
				}
				// no break: the board
			case 'stories':
				$need = isset( $_GET['needs_part'] ) ? sanitize_key( wp_unslash( $_GET['needs_part'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- "Load more" under Needs you (DSP-192)
				if ( isset( NEEDS_LISTS[ $need ] ) ) {
					$from = max( 0, (int) ( $_GET['from'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification
					return array( 'view' => 'needs', 'title' => '', 'project' => $args['project'], 'total' => Stories::count_by_status( $actor, $args['project'] )[ NEEDS_LISTS[ $need ] ] ) + needs_rows( $actor, $args['project'], $need, $from );
				}
				$epic_part = isset( $_GET['epic_part'] ) ? sanitize_key( wp_unslash( $_GET['epic_part'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- an epic row opening in place (DSP-194)
				if ( '' !== $epic_part ) {
					return epic_lanes( $actor, $args['project'], $epic_part );
				}
				if ( isset( $_GET['every_part'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- a part of the list of every story, fetched into the board
					return array( 'view' => 'every', 'title' => '', 'part' => 'rows' === $_GET['every_part'] ? 'rows' : 'section' ) + every_story( $actor, $args['project'], 'rows' === $_GET['every_part'] ); // phpcs:ignore WordPress.Security.NonceVerification
				}
				$brief = Briefing::get( $actor, $args['project'] );
				$need  = isset( $_GET['need'] ) ? sanitize_key( wp_unslash( $_GET['need'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- which list under Needs you is open
				$area  = board_area( $brief['project'] );
				[ $release, $in ] = board_release( $brief['project']['key'] );
				$list  = Stories::list( $actor, $args['project'], array( 'board' => true ) );
				// Who's on what from the board's own cards, every agent: the short briefing is trimmed to its size.
				$brief['team'] = \Dispatch\Service\Team::from( $list );
				$all   = in_release( in_area( $list, $area ), $in );
				$mode  = board_view( $args['view'] ?? '' );
				if ( 'all' !== $mode ) { // the list and the board of epics both draw the epics
					return array( 'view' => 'board', 'mode' => $mode, 'title' => $brief['project']['name'], 'brief' => $brief, 'sharing' => Projects::sharing( $actor, $args['project'] ), 'every' => every_story( $actor, $args['project'] ), 'needs' => needs_you( $actor, $brief['project'], $need ) ) + epics_board( $all, $brief['project'] );
				}
				$cols  = array( 'inbox' => array(), 'ready' => array(), 'active' => array(), 'review' => array(), 'blocked' => array(), 'done' => array(), 'wontdo' => array() );
				foreach ( $all as $s ) {
					$col = 'paused' === $s['status'] ? 'active' : $s['status']; // paused cards sit with Active, marked
					if ( isset( $cols[ $col ] ) ) {
						$cols[ $col ][] = $s;
					}
				}
				usort( $cols['done'], fn( $a, $b ) => strcmp( (string) $b['closed_at'], (string) $a['closed_at'] ) );
				usort( $cols['wontdo'], fn( $a, $b ) => strcmp( (string) $b['closed_at'], (string) $a['closed_at'] ) );
				$more  = more_cards( $actor, $args['project'], $cols );
				if ( $more ) {
					return $more;
				}
				foreach ( array( 'done', 'wontdo' ) as $closed ) {
					$cols[ $closed ] = drawn_first( $actor, $args['project'], $cols[ $closed ] );
				}
				return array( 'view' => 'board', 'mode' => 'all', 'title' => $brief['project']['name'], 'brief' => $brief, 'columns' => $cols, 'area' => $area, 'release' => $release, 'sharing' => Projects::sharing( $actor, $args['project'] ), 'every' => every_story( $actor, $args['project'] ), 'needs' => needs_you( $actor, $brief['project'], $need ) );
			case 'epic':
				return epic_board( $actor, $args['project'], $args['slug'] );
			case 'story':
				$story = Stories::get( $actor, $args['key'] );
				$checklist = 'review' === $story['status'] ? \Dispatch\Service\Docs::review_checklist( (int) Stories::row( $actor, $story['key'] )['project_id'] ) : ''; // DSP-33
				return array( 'view' => 'story', 'title' => "{$story['key']} {$story['title']}", 'story' => $story, 'can_mark' => $actor->can( \Dispatch\Roles::MANAGE ), 'checklist' => $checklist, 'project' => Projects::get( $actor, $story['project'] ), 'moves' => moves_from( $story ), 'known_versions' => \Dispatch\Service\Knowledge::versions( $actor, $story['key'] ) );
			case 'docs':
				return array( 'view' => 'docs', 'title' => __( 'Docs', 'dispatch-theme' ), 'project' => Projects::get( $actor, $args['project'] ), 'docs' => Docs::list( $actor, $args['project'] ) );
			case 'doc':
				$doc = Docs::get( $actor, $args['project'], $args['slug'] );
				return array( 'view' => 'doc', 'title' => $doc['title'], 'project' => Projects::get( $actor, $args['project'] ), 'doc' => $doc );
			case 'memory':
				// A project's memories to review, ?project=KEY (DSP-170, DSP-173); without one, or one the viewer
				// doesn't see, the projects they see, to pick one.
				$only = isset( $_GET['project'] ) ? strtoupper( sanitize_key( wp_unslash( $_GET['project'] ) ) ) : '';
				$review = null;
				if ( '' !== $only ) {
					try {
						$review = \Dispatch\Service\Memory::review( $actor, $only );
					} catch ( \Dispatch\Error $e ) {
						$review = null;
					}
				}
				return array( 'view' => 'memory', 'title' => null === $review ? __( 'Memories', 'dispatch-theme' ) : sprintf( /* translators: %s: a project's key or name */ __( '%s memories', 'dispatch-theme' ), $review['project'] ), 'review' => $review, 'projects' => null === $review ? \Dispatch\Service\Memory::projects( $actor ) : array() );
			case 'guide':
				$actor->must( \Dispatch\Roles::READ, 'read the guide' );
				return array( 'view' => 'guide', 'title' => __( 'Guide', 'dispatch-theme' ), 'markdown' => \Dispatch\Guide::markdown() );
			case 'records': // DSP-252: a project's records, in a table
				return records_screen( $actor, $args['project'] );
			case 'record': // DSP-252: one record, whole
				return record_screen( $actor, $args['project'], (int) $args['slug'] );
			case 'notes':
				return array( 'view' => 'notes', 'title' => __( 'Notes', 'dispatch-theme' ), 'project' => Projects::get( $actor, $args['project'] ), 'notes' => Notes::recent( $actor, $args['project'], 100 ) );
			case 'transcripts': // DSP-107
				$q = isset( $_GET['q'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['q'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a search
				return array( 'view' => 'transcripts', 'title' => __( 'Transcripts', 'dispatch-theme' ), 'project' => Projects::get( $actor, $args['project'] ), 'can_switch' => $actor->is_owner(), 'q' => $q, 'hits' => '' !== $q ? \Dispatch\Service\Transcripts::search( $actor, $args['project'], $q ) : null ) + \Dispatch\Service\Transcripts::list( $actor, $args['project'] );
			case 'transcript':
				$t = \Dispatch\Service\Transcripts::get( $actor, $args['project'], (int) $args['slug'] );
				return array( 'view' => 'transcript', 'title' => sprintf( /* translators: %d: the transcript's number */ __( 'Transcript %d', 'dispatch-theme' ), $t['id'] ), 'project' => Projects::get( $actor, $args['project'] ), 'transcript' => $t );
			case 'calibration': // DSP-42
				return array( 'view' => 'calibration', 'title' => __( 'Calibration', 'dispatch-theme' ), 'project' => Projects::get( $actor, $args['project'] ), 'plan' => plan_view( $actor ) ) + Calibration::get( $actor, $args['project'] );
			case 'ideas': // DSP-155; ?list shows every idea to read, filtered by ?group and ?state (DSP-161), IDEAS_PAGE at a time (DSP-215)
				$get  = fn( string $k ) => isset( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- filters
				$all  = isset( $_GET['list'] ); // phpcs:ignore WordPress.Security.NonceVerification -- a view
				$from = max( 0, (int) $get( 'from' ) );
				if ( $all && 'rows' === $get( 'ideas_part' ) ) { // "Load more": the next page of ideas, fetched into the list
					return array( 'view' => 'idearows', 'title' => '', 'project' => Projects::get( $actor, $args['project'] ), 'ideas' => \Dispatch\Service\Ideas::page( $actor, $args['project'] ), 'list' => \Dispatch\Service\Ideas::list( $actor, $args['project'], $get( 'group' ), $get( 'state' ), $from, IDEAS_PAGE ) );
				}
				// Without the script, Load more opens the page with every idea up to there.
				$list = $all ? \Dispatch\Service\Ideas::list( $actor, $args['project'], $get( 'group' ), $get( 'state' ), 0, $from + IDEAS_PAGE ) : null;
				return array( 'view' => 'ideas', 'title' => __( 'Ideas', 'dispatch-theme' ), 'project' => Projects::get( $actor, $args['project'] ), 'ideas' => \Dispatch\Service\Ideas::page( $actor, $args['project'] ), 'list' => $list );
			case 'releases': // DSP-41
				return array( 'view' => 'releases', 'title' => __( 'Releases', 'dispatch-theme' ), 'project' => Projects::get( $actor, $args['project'] ), 'releases' => Releases::list( $actor, $args['project'] ), 'can_ship' => $actor->can( \Dispatch\Roles::MANAGE ) );
			case 'authorize': // DSP-84: the Claude app asks to connect
				$actor->must( \Dispatch\Roles::WRITE, 'connect an app' );
				$q = oauth_params( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification -- shown, not acted on
				$c = \Dispatch\OAuth::check( $q );
				$error = isset( $_GET['oauth_error'] ) ? sanitize_text_field( wp_unslash( $_GET['oauth_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
				$typed = isset( $_GET['oauth_name'] ) ? sanitize_text_field( wp_unslash( $_GET['oauth_name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
				return array( 'view' => 'authorize', 'title' => sprintf( /* translators: %s: the app's name */ __( 'Connect %s', 'dispatch-theme' ), $c['name'] ), 'client' => $c, 'params' => $q, 'error' => $error, 'name' => '' !== $typed ? $typed : \Dispatch\OAuth::suggest_name( $actor->user_id, $c['name'] ) );
			case 'assets': // DSP-159, DSP-243: the downloads, in the owner's folders
			case 'downloads':
				return array( 'view' => 'assets', 'title' => __( 'Assets', 'dispatch-theme' ), 'project' => Projects::get( $actor, $args['project'] ), 'can_answer' => Projects::owns_key( $actor, $args['project'] ) ) + \Dispatch\Service\Assets::page( $actor, $args['project'] );
			case 'core_memory': // DSP-167
				return array( 'view' => 'core-memory', 'title' => __( 'Core memory', 'dispatch-theme' ), 'project' => Projects::get( $actor, $args['project'] ), 'memory' => \Dispatch\Service\CoreMemory::page( $actor, $args['project'] ) );
			case 'presets': // DSP-169
				return array( 'view' => 'presets', 'title' => __( 'Presets', 'dispatch-theme' ), 'project' => Projects::get( $actor, $args['project'] ), 'page' => \Dispatch\Service\CorePresets::page( $actor, $args['project'] ) );
			case 'questions':
				return array( 'view' => 'questions', 'title' => __( 'Questions', 'dispatch-theme' ), 'project' => Projects::get( $actor, $args['project'] ), 'questions' => \Dispatch\Service\Questions::list( $actor, $args['project'] ), 'can_answer' => Projects::owns_key( $actor, $args['project'] ) );
		}
		return array( 'view' => 'error', 'title' => __( 'Not here', 'dispatch-theme' ), 'status' => 404, 'message' => __( 'There\'s nothing at this address.', 'dispatch-theme' ) );
	} catch ( Error $e ) {
		return array( 'view' => 'error', 'title' => __( 'Not here', 'dispatch-theme' ), 'status' => $e->status, 'message' => $e->getMessage() );
	}
}

/**
 * The old setup page leads to the Dispatch home (DSP-78). The screens' plain forms post back and redirect: the quick
 * add on the board, New project on the projects page and Who can see this on a board (DSP-85).
 */
function handle_post(): void {
	if ( 'setup' === get_query_var( 'dispatch_view' ) ) {
		wp_safe_redirect( url( 'setup' ) );
		exit;
	}
	if ( 'records' === get_query_var( 'dispatch_view' ) && isset( $_GET['csv'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read: the records as CSV (DSP-254)
		try {
			records_csv( Actor::current(), strtoupper( (string) get_query_var( 'dispatch_project' ) ) );
		} catch ( Error $e ) {
			status_header( $e->status );
			wp_die( esc_html( $e->getMessage() ), esc_html__( 'Not here', 'dispatch-theme' ), array( 'response' => (int) $e->status ) );
		}
	}
	if ( 'attachment' === get_query_var( 'dispatch_view' ) ) {
		// A story's file (DSP-43), sent by Dispatch to someone who can see the story; a refusal shows as a page.
		try {
			\Dispatch\Service\Attachments::send( Actor::current(), (int) get_query_var( 'dispatch_slug' ), ! empty( $_GET['thumb'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read: which size to send
		} catch ( Error $e ) {
			status_header( $e->status );
			wp_die( esc_html( $e->getMessage() ), esc_html__( 'Not here', 'dispatch-theme' ), array( 'response' => (int) $e->status ) );
		}
	}
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		return;
	}
	if ( 'authorize' === get_query_var( 'dispatch_view' ) ) {
		$to = authorize( wp_unslash( $_POST ) );
		if ( null !== $to ) {
			wp_redirect( $to ); // phpcs:ignore WordPress.Security.SafeRedirect -- the app's own return address, checked by OAuth::check
			exit;
		}
		return;
	}
	$to = post_redirect( (string) get_query_var( 'dispatch_view' ), strtoupper( (string) get_query_var( 'dispatch_project' ) ), wp_unslash( $_POST ) );
	if ( null !== $to ) {
		wp_safe_redirect( $to );
		exit;
	}
}

/** The authorization request's own words from $from, as strings. */
function oauth_params( array $from ): array {
	$q = array();
	foreach ( \Dispatch\OAuth::PARAMS as $k ) {
		$q[ $k ] = isset( $from[ $k ] ) && is_string( $from[ $k ] ) ? wp_unslash( $from[ $k ] ) : '';
	}
	return $q;
}

/**
 * The consent form's Allow or Deny (DSP-84): returns the app's return address with a code or the refusal, the consent
 * page again with what went wrong, or null when the request itself is bad (the page then says so, and nobody is sent
 * anywhere).
 */
function authorize( array $post ): ?string {
	$q = oauth_params( wp_slash( $post ) );
	try {
		\Dispatch\OAuth::check( $q );
	} catch ( Error $e ) {
		return null;
	}
	$again = fn( string $error ) => add_query_arg( array_map( 'rawurlencode', array_filter( $q ) + array( 'oauth_error' => $error, 'oauth_name' => (string) ( $post['name'] ?? '' ) ) ), home_url( '/oauth/authorize/' ) );
	if ( ! wp_verify_nonce( (string) ( $post['_wpnonce'] ?? '' ), 'dispatch_oauth' ) ) {
		return $again( __( 'The page was open too long; press Allow again.', 'dispatch-theme' ) );
	}
	try {
		if ( 'allow' !== ( $post['choice'] ?? '' ) ) {
			return \Dispatch\OAuth::deny( $q );
		}
		return \Dispatch\OAuth::allow( get_current_user_id(), $q, (string) ( $post['name'] ?? '' ) );
	} catch ( Error $e ) {
		return $again( $e->getMessage() );
	}
}

/**
 * Does what a posted form asks and returns where to go next, or null when the post isn't one of the screens' forms.
 * What happened rides along in the address (added=KEY, error=message ...), encoded, so a message can hold any text.
 */
function post_redirect( string $view, string $project, array $post ): ?string {
	$form = (string) ( $post['dispatch_form'] ?? '' );
	$with = fn( array $args, string $to ) => add_query_arg( array_map( 'rawurlencode', $args ), $to );
	if ( in_array( $form, array( 'friend_ask', 'friend_answer', 'friend_end' ), true ) ) { // from the Projects page or the corner notice, on any page
		return $with( friends_form( $form, $post ), url( 'projects' ) ) . '#friends';
	}
	if ( 'new_project' === $form ) {
		$r = new_project( $post );
		// Prefixed in the address: name and error are WordPress's own query words, and would change the page shown.
		return isset( $r['made'] ) ? url( 'board', $r['made'] ) : $with( array_combine( array_map( fn( $k ) => "np_$k", array_keys( $r ) ), $r ), url( 'projects' ) ) . '#new-project';
	}
	if ( 'story' === $view && 'attach' === $form ) {
		$key = strtoupper( (string) get_query_var( 'dispatch_key' ) );
		return $with( attach( $key, $post, $_FILES['file'] ?? null ), url( 'story', $key ) ) . '#files'; // phpcs:ignore WordPress.Security.NonceVerification -- checked in attach()
	}
	if ( 'story' === $view && 'low_bound' === $form ) {
		$key = strtoupper( (string) get_query_var( 'dispatch_key' ) );
		return $with( low_bound( $key, $post ), url( 'story', $key ) ) . '#facts';
	}
	if ( 'ideas' === $view && in_array( $form, array( 'idea', 'idea_undo', 'idea_group', 'idea_restore' ), true ) ) {
		return $with( idea_form( $project, $form, $post ), url( 'ideas', $project ) );
	}
	if ( 'calibration' === $view && 'plan_reading' === $form ) {
		return $with( plan_reading( $post ), url( 'calibration', $project ) ) . '#plan';
	}
	if ( 'releases' === $view && 'release' === $form ) {
		return $with( release( $project, $post ), url( 'releases', $project ) ) . '#release-' . md5( (string) ( $post['name'] ?? '' ) );
	}
	if ( 'board' !== $view ) {
		return null;
	}
	if ( 'sharing' === $form ) {
		return $with( sharing( $project, $post ), url( 'board', $project ) ) . '#sharing';
	}
	return $with( quick_add( $project, $post ), url( 'board', $project ) );
}

/**
 * Friends (DSP-230): ask by email, answer a request (from the corner notice) or stop being friends, as Friends does.
 * Returns friend_done=what happened, or friend_error=the refusal.
 */
function friends_form( string $form, array $post ): array {
	if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', 'dispatch_friends' ) ) {
		return array( 'friend_error' => __( 'The page was open too long; try again.', 'dispatch-theme' ) );
	}
	try {
		$actor = Actor::current();
		switch ( $form ) {
			case 'friend_ask':
				return array( 'friend_done' => \Dispatch\Service\Friends::ask( $actor, (string) ( $post['email'] ?? '' ) )['message'] );
			case 'friend_answer':
				return array( 'friend_done' => \Dispatch\Service\Friends::answer( $actor, (int) ( $post['id'] ?? 0 ), 'yes' === ( $post['answer'] ?? '' ) )['message'] );
			default:
				return array( 'friend_done' => \Dispatch\Service\Friends::end( $actor, (int) ( $post['user'] ?? 0 ) )['message'] );
		}
	} catch ( Error $e ) {
		return array( 'friend_error' => $e->getMessage() );
	}
}

/**
 * New project, from the projects page (DSP-85): Projects::create, as the agents' update_project with create does, so the same
 * rules and refusals apply. Returns made=KEY, or error=message with what was typed, to fill the form again.
 */
function new_project( array $post ): array {
	$typed = array();
	foreach ( array( 'name', 'key', 'description', 'who' ) as $f ) {
		if ( isset( $post[ $f ] ) && is_string( $post[ $f ] ) && '' !== $post[ $f ] ) {
			$typed[ $f ] = $post[ $f ];
		}
	}
	if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', 'dispatch_new_project' ) ) {
		return array( 'error' => __( 'The page was open too long; make it again.', 'dispatch-theme' ) ) + $typed;
	}
	$who     = $typed['who'] ?? '';
	$private = 'private' === $who ? true : ( 'shared' === $who ? false : null );
	try {
		$p = Projects::create( Actor::current(), $typed['key'] ?? '', $typed['name'] ?? '', trim( $typed['description'] ?? '' ), $private );
		return array( 'made' => $p['key'] );
	} catch ( Error $e ) {
		return array( 'error' => $e->getMessage() ) + $typed;
	}
}

/**
 * Who can see this, from a project's board (DSP-85): make it private or shared (Projects::update), add a person or
 * take one off (Projects::share), as the agents' update_project does. Returns sharing_done=what
 * happened, or sharing_error=the refusal, in plain words.
 */
function sharing( string $project, array $post ): array {
	if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', "dispatch_share_$project" ) ) {
		return array( 'sharing_error' => __( 'The page was open too long; try again.', 'dispatch-theme' ) );
	}
	$actor  = Actor::current();
	$person = trim( (string) ( $post['person'] ?? '' ) );
	$user   = get_user_by( 'login', $person ) ?: get_user_by( 'email', $person );
	$name   = $user ? $user->display_name : $person;
	$owner  = $user && user_can( $user, \Dispatch\Roles::MANAGE ); // the owner sees every project, listed or not
	try {
		switch ( $post['do'] ?? '' ) {
			case 'private':
				Projects::update( $actor, $project, array( 'private' => true ) );
				/* translators: %s: the project's key */
				return array( 'sharing_done' => sprintf( __( '%s is private now: only the people on its list and the owner see it.', 'dispatch-theme' ), $project ) );
			case 'shared':
				Projects::update( $actor, $project, array( 'private' => false ) );
				/* translators: %s: the project's key */
				return array( 'sharing_done' => sprintf( \Dispatch\Service\Projects::shared_with_everyone() ? __( '%s is shared now: everyone with a Dispatch account sees it.', 'dispatch-theme' ) : __( '%s is shared now: your friends see it too, read only.', 'dispatch-theme' ), $project ) );
			case 'add':
				$p = Projects::share( $actor, $project, $person );
				/* translators: 1: a person's name, 2: the project's key */
				$done = sprintf( __( '%1$s is on %2$s\'s list now.', 'dispatch-theme' ), $name, $project );
				return array( 'sharing_done' => $done . ' ' . ( $p['private'] ? ( $owner ? __( 'As the owner, they see every project anyway.', 'dispatch-theme' ) : __( 'They can see it.', 'dispatch-theme' ) ) : __( 'They can see it and work on it.', 'dispatch-theme' ) ) );
			case 'remove':
				$p = Projects::share( $actor, $project, $person, true );
				/* translators: 1: a person's name, 2: the project's key */
				$done = sprintf( __( '%1$s is off %2$s\'s list.', 'dispatch-theme' ), $name, $project );
				return array( 'sharing_done' => $done . ' ' . ( $p['private'] ? ( $owner ? __( 'As the owner, they still see every project.', 'dispatch-theme' ) : __( 'They don\'t see it any more.', 'dispatch-theme' ) ) : ( \Dispatch\Service\Projects::shared_with_everyone() ? __( 'It is shared, so they still see it.', 'dispatch-theme' ) : __( 'It is shared, so if you are friends they still see it, read only.', 'dispatch-theme' ) ) ) );
		}
		return array( 'sharing_error' => __( 'That isn\'t something this form does.', 'dispatch-theme' ) );
	} catch ( Error $e ) {
		return array( 'sharing_error' => $e->getMessage() );
	}
}

/**
 * A screenshot or log from the story page (DSP-43), with a comment saying what it shows. Returns attach_done=what
 * happened, or attach_error=the refusal.
 */
function attach( string $key, array $post, ?array $file ): array {
	if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', "dispatch_attach_$key" ) ) {
		return array( 'attach_error' => __( 'The page was open too long; attach it again.', 'dispatch-theme' ) );
	}
	try {
		if ( ! $file || UPLOAD_ERR_NO_FILE === (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			throw new Error( 'invalid', __( 'Choose a file to attach.', 'dispatch-theme' ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught below; shown escaped
		}
		if ( in_array( (int) $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			throw new Error( 'too_big', __( 'The file is bigger than this server takes in one go.', 'dispatch-theme' ), 413 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught below; shown escaped
		}
		if ( UPLOAD_ERR_OK !== (int) $file['error'] || ! is_readable( (string) $file['tmp_name'] ) || (int) filesize( $file['tmp_name'] ) > \Dispatch\Service\Attachments::MAX_BYTES ) {
			/* translators: %s: the largest file size, like 10 MB */
			throw new Error( 'invalid', sprintf( __( 'The file didn\'t arrive whole, or is over %s.', 'dispatch-theme' ), \Dispatch\Service\Attachments::size( \Dispatch\Service\Attachments::MAX_BYTES ) ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught below; shown escaped
		}
		$a = \Dispatch\Service\Attachments::add( Actor::current(), $key, (string) $file['name'], (string) file_get_contents( $file['tmp_name'] ), (string) ( $post['body'] ?? '' ) );
		/* translators: 1: the file's name, 2: its size */
		return array( 'attach_done' => sprintf( __( 'Attached %1$s (%2$s).', 'dispatch-theme' ), $a['name'], $a['size'] ) );
	} catch ( Error $e ) {
		return array( 'attach_error' => $e->getMessage() );
	}
}

/**
 * Marks a finished story's time as a low bound or not, from its page (DSP-42), as the owner or lead. Returns
 * low_bound_done=what happened, or low_bound_error=the refusal.
 */
function low_bound( string $key, array $post ): array {
	if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', "dispatch_low_bound_$key" ) ) {
		return array( 'low_bound_error' => __( 'The page was open too long; try again.', 'dispatch-theme' ) );
	}
	try {
		$s = Calibration::mark_low_bound( Actor::current(), $key, 'yes' === ( $post['low'] ?? '' ), (string) ( $post['note'] ?? '' ) );
		return array( 'low_bound_done' => $s['low_bound'] ? __( 'Its time is a low bound now: left out of the calibration figures.', 'dispatch-theme' ) : __( 'Its time counts in the calibration figures again.', 'dispatch-theme' ) );
	} catch ( Error $e ) {
		return array( 'low_bound_error' => $e->getMessage() );
	}
}

/**
 * The plan's readings for the calibration page (DSP-157): every one, newest first; whether this person may add one;
 * and the form's starting values: the newest reading's plan, and its weekly reset moved on to the latest one passed.
 */
function plan_view( Actor $actor ): array {
	$readings = \Dispatch\Service\Plan::all( $actor );
	$next     = array( 'plan' => '', 'reset_at' => '' );
	if ( $readings ) {
		$reset = strtotime( $readings[0]['reset_at'] );
		$weeks = max( 0, intdiv( time() - $reset, WEEK_IN_SECONDS ) );
		$next  = array( 'plan' => $readings[0]['plan'], 'reset_at' => gmdate( 'Y-m-d\TH:i:s\Z', $reset + $weeks * WEEK_IN_SECONDS ) );
	}
	return array( 'readings' => $readings, 'can_record' => $actor->is_owner(), 'next' => $next );
}

/**
 * The Ideas page's forms (DSP-155): a choice on the idea shown (yes, later or no, with a note), undo of the last one,
 * the group to sort, or a removed idea restored from the list (DSP-185). Returns idea_done=what happened, or idea_error=the refusal.
 */
function idea_form( string $project, string $form, array $post ): array {
	if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', "dispatch_ideas_$project" ) ) {
		return array( 'idea_error' => __( 'The page was open too long; try again.', 'dispatch-theme' ) );
	}
	$ideas = \Dispatch\Service\Ideas::class;
	try {
		$actor = Actor::current();
		if ( 'idea_group' === $form ) {
			$ideas::set_group( $actor, $project, (string) ( $post['group'] ?? '' ) );
			return array();
		}
		if ( 'idea_restore' === $form ) {
			$i = $ideas::restore( $actor, $project, (int) ( $post['number'] ?? 0 ) );
			/* translators: %s: the idea's title */
			return array( 'idea_done' => sprintf( __( 'Restored: "%s" is back to sort.', 'dispatch-theme' ), $i['title'] ) );
		}
		if ( 'idea_undo' === $form ) {
			$i = $ideas::undo( $actor, $project );
			/* translators: %s: the idea's title */
			return array( 'idea_done' => sprintf( __( 'Undone: "%s" is back to sort.', 'dispatch-theme' ), $i['title'] ) );
		}
		$choice = (string) ( $post['choice'] ?? '' );
		$i      = $ideas::choose( $actor, $project, (int) ( $post['number'] ?? 0 ), $choice, (string) ( $post['note'] ?? '' ) );
		$said   = array( 'yes' => __( 'Yes', 'dispatch-theme' ), 'later' => __( 'Later', 'dispatch-theme' ), 'no' => __( 'No', 'dispatch-theme' ) )[ $i['state'] ] ?? $i['state'];
		/* translators: %s: the new story's key */
		$story  = 'yes' === $i['state'] && $i['story'] ? ' ' . sprintf( __( 'It is %s in the Inbox now.', 'dispatch-theme' ), $i['story'] ) : '';
		/* translators: 1: the choice, like Yes, 2: the idea's title */
		return array( 'idea_done' => sprintf( __( '%1$s: "%2$s".', 'dispatch-theme' ), $said, $i['title'] ) . $story );
	} catch ( Error $e ) {
		return array( 'idea_error' => $e->getMessage() );
	}
}

/** A plan reading from the calibration page's form (DSP-157), as the owner. Returns plan_done or plan_error. */
function plan_reading( array $post ): array {
	if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', 'dispatch_plan_reading' ) ) {
		return array( 'plan_error' => __( 'The page was open too long; add it again.', 'dispatch-theme' ) );
	}
	try {
		$r = \Dispatch\Service\Plan::record( Actor::current(), array_intersect_key( $post, array_flip( array( 'plan', 'reset_at', 'read_at', 'percent', 'machines', 'how', 'notes' ) ) ) );
		return array( 'plan_done' => __( 'Added.', 'dispatch-theme' ) . ' ' . \Dispatch\Service\Plan::line( $r ) );
	} catch ( Error $e ) {
		return array( 'plan_error' => $e->getMessage() );
	}
}

/**
 * A release, from the releases page (DSP-41): mark it shipped, or save its notes (empty: back to the draft), as the
 * owner or lead. Returns release_done=what happened, or release_error=the refusal.
 */
function release( string $project, array $post ): array {
	if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', "dispatch_release_$project" ) ) {
		return array( 'release_error' => __( 'The page was open too long; try again.', 'dispatch-theme' ) );
	}
	$name = (string) ( $post['name'] ?? '' );
	try {
		switch ( $post['do'] ?? '' ) {
			case 'ship':
				$r = Releases::ship( Actor::current(), $project, $name );
				/* translators: 1: the release's name, 2: how many stories went out */
				return array( 'release_done' => sprintf( _n( '%1$s is shipped: %2$d story went out.', '%1$s is shipped: %2$d stories went out.', count( $r['stories'] ), 'dispatch-theme' ), $r['name'], count( $r['stories'] ) ) );
			case 'notes':
				$r = Releases::set_notes( Actor::current(), $project, $name, (string) ( $post['notes'] ?? '' ) );
				/* translators: %s: the release's name */
				return array( 'release_done' => sprintf( $r['drafted'] ? __( '%s\'s notes are drafted from its stories again.', 'dispatch-theme' ) : __( '%s\'s notes are saved.', 'dispatch-theme' ), $r['name'] ) );
		}
		return array( 'release_error' => __( 'That isn\'t something this form does.', 'dispatch-theme' ) );
	} catch ( Error $e ) {
		return array( 'release_error' => $e->getMessage() );
	}
}

/** Adds the story; returns the query args the board shows: added=KEY, or error=message. */
function quick_add( string $project, array $post ): array {
	if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', "dispatch_add_$project" ) ) {
		return array( 'error' => __( 'The page was open too long; add it again.', 'dispatch-theme' ) );
	}
	try {
		$story = Stories::add( Actor::current(), $project, (string) ( $post['title'] ?? '' ), '', (string) ( $post['type'] ?? 'story' ) );
		return array( 'added' => $story['key'] );
	} catch ( Error $e ) {
		return array( 'error' => $e->getMessage() );
	}
}

/**
 * What a person can do next with a story, for the story page's buttons: [tool, to, label, fixed input]. The workflow
 * decides whether it's allowed; this only offers what exists from here. Starting and stopping work are check out and
 * check in; the rest are moves.
 */
function moves_from( array $s ): array {
	$out = array();
	$st  = $s['status'];
	if ( in_array( $st, array( 'ready', 'paused', 'blocked' ), true ) && 'epic' !== $s['type'] ) {
		$out[] = array( 'check_out', 'active', 'ready' === $st ? __( 'Check it out (start work)', 'dispatch-theme' ) : __( 'Check it out again', 'dispatch-theme' ), array() );
	}
	if ( in_array( $st, array( 'active', 'paused' ), true ) ) {
		$out[] = array( 'check_in', 'review', __( 'Check in: done', 'dispatch-theme' ), array( 'how' => 'done' ) );
		if ( 'active' === $st ) {
			$out[] = array( 'check_in', 'paused', __( 'Check in: pause', 'dispatch-theme' ), array( 'how' => 'pause' ) );
		}
		$out[] = array( 'check_in', 'ready', __( 'Check in: hand back', 'dispatch-theme' ), array( 'how' => 'hand_back' ) );
	}
	foreach ( \Dispatch\Service\Workflow::MOVES[ $st ] ?? array() as $to ) {
		if ( in_array( $st, array( 'active', 'paused' ), true ) && in_array( $to, array( 'review', 'paused' ), true ) ) {
			continue; // check in covers these
		}
		$out[] = array( 'move', $to, 'review' === $st && 'paused' === $to ? __( 'Send it back (say what is missing)', 'dispatch-theme' ) : sprintf( /* translators: %s: a status, like Blocked */ __( 'Move to %s', 'dispatch-theme' ), status_label( $to ) ), array( 'to' => $to ) );
	}
	return $out;
}

/**
 * An agent's name, with its person's when that is someone else (DSP-34): "claude (Sam Lee)". Your own agents
 * go by their names alone.
 */
function whose( string $agent, ?string $person ): string {
	$person = trim( (string) $person );
	return '' === $person || $person === wp_get_current_user()->display_name ? $agent : "$agent ($person)";
}

/** The address of a screen. */
function url( string $view, string $a = '', string $b = '' ): string {
	switch ( $view ) {
		case 'board':
			return home_url( "/p/$a/" );
		case 'view':
			return home_url( "/p/$a/?view=$b" );
		case 'epic':
			return home_url( "/p/$a/e/$b/" );
		case 'notes':
			return home_url( "/p/$a/notes/" );
		case 'questions':
			return home_url( "/p/$a/questions/" );
		case 'releases':
			return home_url( "/p/$a/releases/" );
		case 'ideas':
			return home_url( "/p/$a/ideas/" );
		case 'records':
		case 'experiments':
			return home_url( "/p/$a/records/" );
		case 'record': // $b: its number, like R12 or 12
			return home_url( "/p/$a/records/R" . \Dispatch\Service\Records::number( $b ) . '/' );
		case 'stories':
			return home_url( "/p/$a/stories/" );
		case 'assets':
		case 'downloads':
			return home_url( "/p/$a/assets/" );
		case 'core_memory':
			return home_url( "/p/$a/core-memory/" );
		case 'presets':
			return home_url( "/p/$a/presets/" );
		case 'calibration':
			return home_url( "/p/$a/calibration/" );
		case 'transcripts':
			return home_url( "/p/$a/transcripts/" . ( '' !== $b ? "$b/" : '' ) );
		case 'docs':
			return home_url( "/p/$a/docs/" );
		case 'doc':
			return home_url( "/p/$a/docs/$b/" );
		case 'story':
			return home_url( "/s/$a/" );
		case 'memory':
			return home_url( '/memory/' );
		case 'setup': // where computers are set up: the Dispatch home in the back end (DSP-78)
			return \Dispatch\Admin\Home::url();
	}
	return home_url( '/' );
}

/** "2:02 PM" today, "Nov 29, 2:02 PM" before, in the site's time zone. Takes the services' ISO times. */
function when( ?string $iso ): string {
	return $iso ? Time::short( gmdate( 'Y-m-d H:i:s', strtotime( $iso ) ) ) : '';
}

/**
 * Measured tokens, output first (the costly part), cache reads last (the cheap bulk); "not measured" once work has
 * started without the hook, and nothing before work starts.
 */
function tokens( array $s ): ?string {
	$t = $s['tokens'];
	if ( ! $t ) {
		return null === $s['working_minutes'] || $s['untimed'] ? null : __( 'not measured', 'dispatch-theme' );
	}
	return token_line( $t );
}

/** One kind of a story's measured tokens, in a line. */
function token_line( array $t ): string {
	$n = fn( $v ) => $v >= 1000000 ? round( $v / 1000000, 1 ) . 'M' : ( $v >= 1000 ? round( $v / 1000 ) . 'k' : (string) $v );
	/* translators: 1: output tokens, 2: input tokens, 3: cache written, 4: cache read, 5: how many stretches, 6: the models, 7: ", uncertain" or nothing */
	return sprintf( _n( '%1$s output, %2$s input, %3$s cache written, %4$s cache read (%5$d stretch%6$s)%7$s', '%1$s output, %2$s input, %3$s cache written, %4$s cache read (%5$d stretches%6$s)%7$s', $t['stretches'], 'dispatch-theme' ),
		$n( $t['output'] ), $n( $t['input'] ), $n( $t['cache_write'] ), $n( $t['cache_read'] ), $t['stretches'], $t['models'] ? ', ' . implode( ', ', $t['models'] ) : '', $t['uncertain'] ? __( ', uncertain', 'dispatch-theme' ) : '' );
}

/**
 * What Dispatch itself took of a story's tokens (DSP-100): its calls and results, the skill and its tool definitions,
 * as the hook estimates them. Nothing when no stretch counted it.
 */
function dispatch_share( array $s ): ?string {
	$d = $s['tokens']['dispatch'] ?? null;
	/* translators: %s: a number of tokens */
	return null === $d ? null : sprintf( __( 'about %s tokens (estimated from the transcript)', 'dispatch-theme' ), number_format_i18n( $d ) );
}

/**
 * A story's test runs (DSP-120), for its facts: "5 runs, 42m (dev 4, 30m; review 1, 12m); whole suite passed Dec 2 by
 * dispatch dev 1 (dev, 12m)". Null when the hook found none.
 */
function test_line( ?array $t ): ?string {
	if ( ! $t ) {
		return null;
	}
	/* translators: 1: how many test runs, 2: their time, like 42m */
	$line = sprintf( _n( '%1$d run, %2$s', '%1$d runs, %2$s', $t['runs'], 'dispatch-theme' ), $t['runs'], minutes( $t['minutes'] ) );
	if ( $t['review']['runs'] ) {
		/* translators: 1: the dev's runs, 2: their time, 3: the reviewer's runs, 4: their time */
		$line .= ' ' . sprintf( __( '(dev %1$d, %2$s; review %3$d, %4$s)', 'dispatch-theme' ), $t['dev']['runs'], minutes( $t['dev']['minutes'] ), $t['review']['runs'], minutes( $t['review']['minutes'] ) );
	}
	if ( ! empty( $t['waiting_minutes'] ) ) {
		/* translators: %s: a time, like 12m */
		$line .= ', ' . sprintf( __( '%s of it waiting with nothing else on', 'dispatch-theme' ), minutes( $t['waiting_minutes'] ) );
	}
	$w = $t['whole_passed'];
	/* translators: 1: when, 2: the agent, 3: dev or review, 4: how long it took */
	$passed = $w ? sprintf( __( 'whole suite passed %1$s by %2$s (%3$s, %4$s)', 'dispatch-theme' ), when( $w['at'] ), $w['agent'], $w['kind'], minutes( $w['minutes'] ) ) : '';
	return $line . '; ' . ( $w ? $passed : ( $t['whole_runs'] ? __( 'no whole-suite run known to have passed', 'dispatch-theme' ) : __( 'filtered runs only', 'dispatch-theme' ) ) );
}

/**
 * A project's Dispatch cost against its budget (DSP-100), for the top of the board: "Dispatch costs about 3,200 tokens
 * a stretch (budget 5,000; 3 over it) and 4,100 a story, over 52 stretches and 42 stories." A stretch is one
 * check-out to check-in.
 */
function dispatch_cost( ?array $c ): ?string {
	if ( ! $c ) {
		return null;
	}
	/* translators: %s: how many stretches went over the budget */
	$over       = $c['stretches_over_budget'] ? sprintf( __( '; %s over it', 'dispatch-theme' ), number_format_i18n( $c['stretches_over_budget'] ) ) : '';
	/* translators: %s: a number of stretches */
	$stretches  = sprintf( _n( '%s stretch', '%s stretches', $c['stretches'], 'dispatch-theme' ), number_format_i18n( $c['stretches'] ) );
	/* translators: %s: a number of stories */
	$stories    = sprintf( _n( '%s story', '%s stories', $c['stories'], 'dispatch-theme' ), number_format_i18n( $c['stories'] ) );
	/* translators: 1: tokens a stretch, 2: the budget, 3: "; N over it" or nothing, 4: tokens a story, 5: the stretches, 6: the stories */
	return sprintf( __( 'Dispatch costs about %1$s tokens a stretch (budget %2$s%3$s) and %4$s a story, over %5$s and %6$s.', 'dispatch-theme' ), number_format_i18n( $c['per_stretch'] ), number_format_i18n( $c['budget'] ),
		$over, number_format_i18n( $c['per_story'] ), $stretches, $stories );
}

/**
 * A finished story's wall clock (DSP-128): the build and review time with the time it waited on its own tests named
 * within it (DSP-130), then the waits named apart, like "2h 10m, including 48m waiting on tests, plus 26h waiting for
 * review and 3h blocked". Null for a story not closed yet.
 */
function wall_line( ?array $w ): ?string {
	if ( ! $w ) {
		return null;
	}
	$waits = array_filter( array(
		/* translators: %s: a time, like 26h */
		$w['waiting_for_review_minutes'] ? sprintf( __( '%s waiting for review', 'dispatch-theme' ), minutes( $w['waiting_for_review_minutes'] ) ) : null,
		/* translators: %s: a time, like 3h */
		$w['blocked_minutes'] ? sprintf( __( '%s blocked', 'dispatch-theme' ), minutes( $w['blocked_minutes'] ) ) : null,
	) );
	/* translators: %s: a time, like 48m */
	$tests = ! empty( $w['waiting_on_tests_minutes'] ) ? sprintf( __( ', including %s waiting on tests', 'dispatch-theme' ), minutes( $w['waiting_on_tests_minutes'] ) ) : '';
	/* translators: %s: the waits, joined with "and" */
	return minutes( $w['minutes'] ) . $tests . ( $waits ? sprintf( __( ', plus %s', 'dispatch-theme' ), implode( __( ' and ', 'dispatch-theme' ), $waits ) ) : '' );
}

/** A measured size in its unit (DSP-131): "1,070 KB ported", "12.5 functions". */
function size_text( $n, string $unit ): string {
	return number_format( (float) $n, floor( (float) $n ) === (float) $n ? 0 : 2 ) . ' ' . $unit;
}

/**
 * Re-scoped apart from mis-estimated, for the calibration page (DSP-133): "2 re-scoped (counted at their new size);
 * 3 mis-estimated (under half or over twice their size's typical time)". $misestimated is null before there are figures.
 */
function rescope_line( int $rescoped, ?int $misestimated ): string {
	/* translators: %d: how many stories were re-scoped */
	$parts = array( sprintf( __( '%d re-scoped (counted at their new size)', 'dispatch-theme' ), $rescoped ) );
	if ( null !== $misestimated ) {
		/* translators: %d: how many stories were mis-estimated */
		$parts[] = sprintf( __( '%d mis-estimated (under half or over twice their size\'s typical time)', 'dispatch-theme' ), $misestimated );
	}
	return implode( '; ', $parts ) . '.';
}

/** A date as "Mar 3, 2027", from "2027-03-03". */
function day( ?string $ymd ): ?string {
	return $ymd ? gmdate( 'M j, Y', strtotime( $ymd . ' UTC' ) ) : null;
}

/**
 * Where a project's measured size stands (DSP-131), for the board's header and the calibration page: "120 of 1,000 KB
 * ported done, 880 left; 4 KB ported an hour of wall clock. Finish about May 6, 2027 (Apr 5 to Jun 26, 2027)." Null
 * when the project sets no unit.
 */
function measured_line( ?array $m ): ?string {
	if ( ! $m ) {
		return null;
	}
	$num  = fn( $v ) => number_format( (float) $v, floor( (float) $v ) === (float) $v ? 0 : 2 );
	$line = null === $m['total']
		/* translators: %s: a measured size, like 120 KB ported */
		? sprintf( __( '%s done', 'dispatch-theme' ), size_text( $m['done'], $m['unit'] ) )
		/* translators: 1: how much is done, 2: the whole size with its unit, 3: how much is left */
		: sprintf( __( '%1$s of %2$s done, %3$s left', 'dispatch-theme' ), $num( $m['done'] ), size_text( $m['total'], $m['unit'] ), $num( $m['left'] ) );
	/* translators: %s: a rate, like 4 KB ported */
	$line .= null === $m['rate_per_hour'] ? __( '; no rate until a finished story has a size.', 'dispatch-theme' ) : sprintf( __( '; %s an hour of wall clock.', 'dispatch-theme' ), size_text( $m['rate_per_hour'], $m['unit'] ) );
	$f = $m['finish'];
	if ( $f && $f['date'] ) {
		/* translators: 1: the earliest date, 2: the latest date */
		$range = $f['earliest'] ? sprintf( __( ' (%1$s to %2$s)', 'dispatch-theme' ), day( $f['earliest'] ), $f['latest'] ? day( $f['latest'] ) : __( 'no latest date yet', 'dispatch-theme' ) ) : __( ' (a range after two full weeks of work)', 'dispatch-theme' );
		/* translators: 1: a date, 2: its range */
		$line .= ' ' . sprintf( __( 'Finish about %1$s%2$s.', 'dispatch-theme' ), day( $f['date'] ), $range );
	}
	return $line;
}

/**
 * The burndown (DSP-131): what was left after each finished story, as a line, and a dashed line from the last point
 * to the projected finish at zero. Inline SVG, sized by its view box.
 */
function burndown_svg( ?array $m ): string {
	if ( ! $m || count( $m['burndown'] ) < 2 || ! $m['total'] ) {
		return '';
	}
	$times = array_map( fn( $p ) => strtotime( $p['at'] ), $m['burndown'] );
	$end   = $m['finish'] && $m['finish']['date'] ? strtotime( $m['finish']['date'] . ' UTC' ) : max( $times );
	$t0    = min( $times );
	$span  = max( 1, max( $end, max( $times ) ) - $t0 );
	$x     = fn( int $t ) => round( 10 + 580 * ( $t - $t0 ) / $span, 1 );
	$y     = fn( $left ) => round( 10 + 180 * ( 1 - (float) $left / (float) $m['total'] ), 1 );
	$pts   = implode( ' ', array_map( fn( $p, $t ) => $x( $t ) . ',' . $y( $p['left'] ), $m['burndown'], $times ) );
	$last  = end( $m['burndown'] );
	$ahead = $m['finish'] && $m['finish']['date'] ? '<line class="ahead" x1="' . $x( max( $times ) ) . '" y1="' . $y( $last['left'] ) . '" x2="' . $x( $end ) . '" y2="' . $y( 0 ) . '" />' : '';
	return '<svg class="burndown" viewBox="0 0 600 200" role="img" aria-label="' . esc_attr( sprintf( /* translators: %s: the size left, like 880 KB ported */ __( 'Burndown: %s left', 'dispatch-theme' ), size_text( $last['left'], $m['unit'] ) ) ) . '">'
		. '<line class="axis" x1="10" y1="190" x2="590" y2="190" /><polyline class="done" points="' . esc_attr( $pts ) . '" />' . $ahead . '</svg>';
}

/** 135 -> "2h 15m". */
function minutes( ?int $m ): string {
	if ( null === $m ) {
		return '';
	}
	return \Dispatch\Service\Estimates::time_label( $m );
}

/**
 * Markdown to HTML, for docs and the guide: headings, paragraphs, lists, tables, code blocks, `code`, **bold**,
 * *italic* and links. Everything is escaped first, so nothing in the text can become HTML of its own.
 */
function markdown( string $md ): string {
	$lines = explode( "\n", str_replace( "\r\n", "\n", $md ) );
	$html  = '';
	$para  = array();
	$list  = null;
	$flush = function () use ( &$html, &$para, &$list ) {
		if ( $para ) {
			$html .= '<p>' . inline( implode( ' ', $para ) ) . "</p>\n";
			$para  = array();
		}
		if ( $list ) {
			$html .= "</$list>\n";
			$list  = null;
		}
	};
	for ( $i = 0, $n = count( $lines ); $i < $n; $i++ ) {
		$line = $lines[ $i ];
		if ( preg_match( '/^```/', $line ) ) {
			$flush();
			$code = array();
			for ( $i++; $i < $n && ! preg_match( '/^```/', $lines[ $i ] ); $i++ ) {
				$code[] = $lines[ $i ];
			}
			$html .= '<pre><code>' . esc_html( implode( "\n", $code ) ) . "</code></pre>\n";
		} elseif ( preg_match( '/^(#{1,4})\s+(.*)$/', $line, $m ) ) {
			$flush();
			$h     = max( 2, strlen( $m[1] ) ); // the page has its own h1, so # and ## both become h2
			$text  = inline( $m[2] );
			$html .= "<h$h id=\"" . esc_attr( sanitize_title( wp_strip_all_tags( $text ) ) ) . "\">$text</h$h>\n"; // linkable: /guide/#points
		} elseif ( preg_match( '/^\s*\|.*\|\s*$/', $line ) ) {
			$flush();
			$rows = array();
			for ( ; $i < $n && preg_match( '/^\s*\|.*\|\s*$/', $lines[ $i ] ); $i++ ) {
				$rows[] = array_map( 'trim', explode( '|', trim( trim( $lines[ $i ] ), '|' ) ) );
			}
			$i--;
			$html .= '<table>';
			foreach ( $rows as $r => $cells ) {
				if ( 1 === $r && preg_match( '/^[\s:|-]+$/', implode( '|', $cells ) ) ) {
					continue;
				}
				$tag   = 0 === $r ? 'th' : 'td';
				$html .= '<tr>' . implode( '', array_map( fn( $c ) => "<$tag>" . inline( $c ) . "</$tag>", $cells ) ) . '</tr>';
			}
			$html .= "</table>\n";
		} elseif ( preg_match( '/^\s*(?:([-*])|(\d+)\.)\s+(.*)$/', $line, $m ) ) {
			$type = '' !== $m[1] ? 'ul' : 'ol';
			if ( $para || ( $list && $list !== $type ) ) {
				$flush();
			}
			if ( ! $list ) {
				$html .= "<$type>";
				$list  = $type;
			}
			$item = $m[3];
			while ( $i + 1 < $n && preg_match( '/^\s{2,}\S/', $lines[ $i + 1 ] ) && ! preg_match( '/^\s*(?:[-*]|\d+\.)\s/', $lines[ $i + 1 ] ) ) {
				$item .= ' ' . trim( $lines[ ++$i ] );
			}
			$html .= '<li>' . inline( $item ) . '</li>';
		} elseif ( '' === trim( $line ) ) {
			$flush();
		} else {
			if ( $list ) {
				$flush();
			}
			$para[] = trim( $line );
		}
	}
	$flush();
	return $html;
}

/** One line of Markdown: escaped, then `code`, **bold**, *italic*, [links](https://...) and bare addresses. */
function inline( string $s ): string {
	$codes = array();
	$s     = preg_replace_callback( '/`([^`]+)`/', function ( $m ) use ( &$codes ) {
		$codes[] = '<code>' . esc_html( $m[1] ) . '</code>';
		return "\x00" . ( count( $codes ) - 1 ) . "\x00";
	}, $s );
	$s = esc_html( $s );
	$s = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $s );
	$s = preg_replace( '/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/', '<em>$1</em>', $s );
	$s = preg_replace_callback( '/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/', fn( $m ) => '<a href="' . esc_url( html_entity_decode( $m[2] ) ) . '">' . $m[1] . '</a>', $s );
	$s = make_clickable( $s );
	return preg_replace_callback( '/\x00(\d+)\x00/', fn( $m ) => $codes[ (int) $m[1] ], $s );
}

/** Plain text kept as written: escaped, line breaks kept, web addresses made links. */
function text( ?string $s ): string {
	return make_clickable( esc_html( (string) $s ) );
}

/**
 * The inline tags a translated sentence may hold: a link, bold, code and the like (wp_kses( sprintf( __( ... ) ), INLINE )),
 * so a sentence with a link in it is translated whole.
 */
const INLINE = array(
	'a'      => array( 'href' => true, 'target' => true, 'class' => true, 'title' => true ),
	'b'      => array(),
	'strong' => array(),
	'em'     => array(),
	'code'   => array(),
	'span'   => array( 'class' => true, 'title' => true ),
	'small'  => array(),
);

const STATUS_LABELS = array(
	'inbox'   => 'Inbox',
	'ready'   => 'Ready',
	'active'  => 'Active',
	'paused'  => 'Paused',
	'review'  => 'Review',
	'blocked' => 'Blocked',
	'done'    => 'Done',
	'wontdo'  => "Won't do",
);

/** A status's name for people, translated (STATUS_LABELS keeps the order and the English). */
function status_label( string $status ): string {
	$labels = array(
		'inbox'   => __( 'Inbox', 'dispatch-theme' ),
		'ready'   => __( 'Ready', 'dispatch-theme' ),
		'active'  => __( 'Active', 'dispatch-theme' ),
		'paused'  => __( 'Paused', 'dispatch-theme' ),
		'review'  => __( 'Review', 'dispatch-theme' ),
		'blocked' => __( 'Blocked', 'dispatch-theme' ),
		'done'    => __( 'Done', 'dispatch-theme' ),
		'wontdo'  => __( 'Won\'t do', 'dispatch-theme' ),
	);
	return $labels[ $status ] ?? $status;
}

/*
 * The board of epics (DSP-72). The main board shows a project's top-level epics in three columns that follow their
 * stories; each epic opens its own board of stories, which drag as on the flat board. Nothing here changes data: an
 * epic's place comes from its stories every time the page is drawn.
 */

/** The main board's three columns for epics, with the hint under each heading. */
const EPIC_COLUMNS = array(
	'next'     => array( 'Up next', 'No story has started yet.' ),
	'progress' => array( 'In progress', 'At least one story started or finished.' ),
	'done'     => array( 'Done', 'Every story is done.' ),
);

/** EPIC_COLUMNS for people, translated: column => [ label, hint ]. */
function epic_columns(): array {
	return array(
		'next'     => array( __( 'Up next', 'dispatch-theme' ), __( 'No story has started yet.', 'dispatch-theme' ) ),
		'progress' => array( __( 'In progress', 'dispatch-theme' ), __( 'At least one story started or finished.', 'dispatch-theme' ) ),
		'done'     => array( __( 'Done', 'dispatch-theme' ), __( 'Every story is done.', 'dispatch-theme' ) ),
	);
}

/** An epic's own board: five columns of stories. */
const EPIC_BOARD_COLUMNS = array( 'ready', 'active', 'review', 'blocked', 'done' );

/**
 * A column's count on the flat board: its stories, not its epics (an epic's status follows its pieces), with the
 * paused ones that sit in Active named apart: "2", or "2 + 1 paused".
 */
function column_count( array $cards ): string {
	$stories = array_filter( $cards, fn( $s ) => 'epic' !== $s['type'] );
	$paused  = count( array_filter( $stories, fn( $s ) => 'paused' === $s['status'] ) );
	return ( count( $stories ) - $paused ) . ( $paused ? " + $paused paused" : '' );
}

/** How many cards a Done or Won't do column draws at first, and how many more each "Show more" adds. */
const CLOSED_PAGE = 50;

/**
 * The next page of a closed column, for its "Show 50 more" button (?more=done&from=50): only those cards, drawn as the
 * board draws them, and how many are left after them. Null for any other request. Open columns always draw every card.
 */
function more_cards( Actor $actor, string $project, array $columns, array $extra = array() ): ?array {
	$status = isset( $_GET['more'] ) ? sanitize_key( wp_unslash( $_GET['more'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a page of cards
	if ( ! in_array( $status, array( 'done', 'wontdo' ), true ) || ! isset( $columns[ $status ] ) ) {
		return null;
	}
	$from = isset( $_GET['from'] ) ? max( 0, (int) $_GET['from'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
	return array(
		'view'   => 'more',
		'title'  => '',
		'status' => $status,
		'cards'  => Stories::full( $actor, $project, array_slice( $columns[ $status ], $from, CLOSED_PAGE ) ),
		'from'   => $from + CLOSED_PAGE,
		'left'   => max( 0, count( $columns[ $status ] ) - $from - CLOSED_PAGE ),
	) + $extra;
}

/**
 * A closed column with the cards it draws first in their whole shape: the board lists finished stories light
 * (Stories::closed_cards), enough to count and tally them, and only the drawn ones need the rest.
 */
function drawn_first( Actor $actor, string $project, array $cards ): array {
	return array_merge( Stories::full( $actor, $project, array_slice( $cards, 0, CLOSED_PAGE ) ), array_slice( $cards, CLOSED_PAGE ) );
}

/** How many rows the list of every story under the board (DSP-195) draws at first, and how many each "Load more" adds. */
const EVERY_PAGE = 25;

/** How many ideas the Ideas page's list shows at a time (DSP-215). */
const IDEAS_PAGE = 25;

/**
 * The list of every story under the board (DSP-195): a tab for each status with its count, the stories in the chosen
 * one, newest change first, a page at a time, and a search over titles and bodies (as list_stories' query). Read from
 * ?every (the tab), ?q and ?from. A page drawn whole shows every row up to from plus a page, so it works without the
 * script; $rows_only gives just the page from ?from, for "Load more" to put in place.
 */
function every_story( Actor $actor, string $project, bool $rows_only = false ): array {
	$get    = fn( string $k ) => isset( $_GET[ $k ] ) ? trim( sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a view
	$q      = $get( 'q' );
	$counts = array_intersect_key( Stories::count_by_status( $actor, $project, array( 'query' => $q ) ), STATUS_LABELS );
	$counts = array_merge( STATUS_LABELS, $counts ); // in the board's order
	$status = $get( 'every' );
	if ( ! isset( $counts[ $status ] ) ) { // Ready first, or else the first tab that has any
		$status = $counts['ready'] ? 'ready' : ( array_key_first( array_filter( $counts ) ) ?? 'ready' );
	}
	$from = max( 0, (int) $get( 'from' ) );
	$page = $rows_only ? array( 'offset' => $from, 'limit' => EVERY_PAGE ) : array( 'offset' => 0, 'limit' => $from + EVERY_PAGE );
	$rows = Stories::list( $actor, $project, array( 'status' => $status, 'query' => $q, 'changed_first' => true ) + $page );
	return array(
		'project' => $project,
		'board'   => 'epics' === $get( 'view' ) ? 'epics' : '', // the board it is under (its ?view)
		'status'  => $status,
		'q'       => $q,
		'counts'  => $counts,
		'rows'    => $rows,
		'next'    => $page['offset'] + count( $rows ), // where "Load more" starts
		'total'   => $counts[ $status ],
	);
}

/** How many rows each list under "Needs you" shows at a time (DSP-192). */
const NEEDS_PAGE = 25;
// Who's working (DSP-193): an agent stopped under this many minutes ago shows amber, longer grey; holding more than
// AGENT_HEAVY stories besides its first shows red.
const AGENT_IDLE_MINUTES = 180;
const AGENT_HEAVY        = 10;
// Where each version stands (DSP-194): the epic rows shown before "Show the other N", and the stories each lane shows
// when a row opens in place (its own board has the rest).
const EPIC_ROWS  = 12;
const LANE_CARDS = 8;

/** The lists under "Needs you" that page with Load more, and the status each lists. */
const NEEDS_LISTS = array( 'inbox' => 'inbox', 'review' => 'review', 'blocked' => 'blocked' );

/**
 * The board's "Needs you" row (DSP-192): what only the owner clears, each with its count and what opens under it.
 * Questions open with each agent's recommendation and a way to answer; Ideas goes to the Ideas page; the Inbox, the
 * stories waiting to be checked and the Blocked ones list NEEDS_PAGE at a time, newest change first, each Blocked one
 * saying what it waits on. $open is the one shown open (?need), or the questions while any wait; only its rows are
 * read here, and the script fetches another's when it opens. $project is the briefing's, with its counts.
 */
function needs_you( Actor $actor, array $project, string $open = '' ): array {
	$key       = $project['key'];
	$questions = \Dispatch\Service\Questions::list( $actor, $key, 'open' );
	$open      = in_array( $open, array( 'questions', 'inbox', 'review', 'blocked' ), true ) ? $open : ( $questions ? 'questions' : '' );
	$lists     = array();
	foreach ( NEEDS_LISTS as $need => $status ) {
		$lists[ $need ] = ( $need === $open ? needs_rows( $actor, $key, $need, 0 ) : array( 'need' => $need, 'rows' => null, 'next' => 0 ) ) + array( 'total' => (int) $project['counts'][ $status ] );
	}
	return array(
		'project'    => $key,
		'open'       => $open,
		'questions'  => $questions,
		'can_answer' => Projects::owns_key( $actor, $key ),
		'review_on'  => (bool) $project['review'],
		'blocked'    => \Dispatch\Service\Blocked::split( (int) Projects::row( $actor, $key )['id'] ),
		'lists'      => $lists,
	);
}

/** A page of one list under "Needs you" from $from: its rows and where Load more starts. */
function needs_rows( Actor $actor, string $project, string $need, int $from ): array {
	$rows = Stories::list( $actor, $project, array( 'status' => NEEDS_LISTS[ $need ], 'changed_first' => true, 'offset' => $from, 'limit' => NEEDS_PAGE ) );
	return array( 'need' => $need, 'rows' => $rows, 'next' => $from + count( $rows ) );
}

/** A link to the board with one "Needs you" list open, at a page of it. */
function needs_url( string $project, string $need, int $from = 0 ): string {
	return add_query_arg( array_filter( array( 'need' => $need, 'from' => $from ?: false ) ), url( 'board', $project ) ) . '#needs';
}

/** A link to the list of every story with these changes to its tab, search or page, kept at the list. */
function every_url( array $e, array $set ): string {
	$keep = array( 'view' => $e['board'], 'every' => $e['status'], 'q' => $e['q'], 'from' => '' );
	return add_query_arg( array_map( fn( $v ) => '' === $v ? false : $v, $set + $keep ), url( 'board', $e['project'] ) ) . '#every';
}

/** The counts at the top of the board of epics, of stories by status. */
const HEAD_COUNTS = array( 'ready', 'active', 'paused', 'review', 'blocked', 'done' );

/** Where a story counts in an epic's progress, by its status. Won't do counts nowhere; Inbox waits with Ready. */
const EPIC_BUCKETS = array(
	'inbox'   => 'ready',
	'ready'   => 'ready',
	'active'  => 'active',
	'paused'  => 'active',
	'review'  => 'review',
	'blocked' => 'blocked',
	'done'    => 'done',
);

/**
 * Which board a person sees (DSP-196): the list ("list", the default: Needs you, Who's working, Where each version
 * stands, Every story), or the kanban board of epic columns ("epics") or of every story ("all"). ?view= picks one and
 * is remembered for that person: the layout (list or board) and, for the board, which of the two.
 */
function board_view( string $asked ): string {
	$user = get_current_user_id();
	if ( in_array( $asked, array( 'list', 'epics', 'all' ), true ) ) {
		if ( $user ) {
			update_user_meta( $user, 'dispatch_board_layout', 'list' === $asked ? 'list' : 'board' );
			if ( 'list' !== $asked ) {
				update_user_meta( $user, 'dispatch_board_view', $asked );
			}
		}
		return $asked;
	}
	if ( ! $user || 'board' !== get_user_meta( $user, 'dispatch_board_layout', true ) ) {
		return 'list';
	}
	return 'all' === get_user_meta( $user, 'dispatch_board_view', true ) ? 'all' : 'epics';
}

/** A project's stories as a tree: by key, and each epic's direct pieces in board order. */
function epic_tree( array $all ): array {
	$by   = array();
	$kids = array();
	foreach ( $all as $s ) {
		$by[ $s['key'] ] = $s;
		if ( $s['parent'] ) {
			$kids[ $s['parent'] ][] = $s;
		}
	}
	return array( 'by' => $by, 'kids' => $kids );
}

/** Every story (not epic) under an epic, through its sub-epics; a sub-epic that won't be done takes its stories with it. */
function stories_under( string $key, array $kids, int $depth = 0 ): array {
	$out = array();
	foreach ( $kids[ $key ] ?? array() as $s ) {
		if ( 'epic' !== $s['type'] ) {
			$out[] = $s;
		} elseif ( 'wontdo' !== $s['status'] && $depth < Stories::EPIC_LEVELS ) {
			$out = array_merge( $out, stories_under( $s['key'], $kids, $depth + 1 ) );
		}
	}
	return $out;
}

/**
 * How far a set of stories has got: how many in each place, their points (the bar's widths), how many and how many
 * points are done, and who is working on them (the helper's part of the name). Won't do stories don't count.
 */
function epic_tally( array $stories ): array {
	$t = array( 'n' => 0, 'points' => 0, 'points_done' => 0, 'unsized_done' => 0, 'holders' => array() );
	$w = array( 'done' => 0, 'review' => 0, 'active' => 0, 'blocked' => 0, 'ready' => 0 ); // the bar's order
	$t += array_fill_keys( array_keys( $w ), 0 );
	foreach ( $stories as $s ) {
		$bucket = EPIC_BUCKETS[ $s['status'] ] ?? null;
		if ( ! $bucket ) {
			continue;
		}
		$points = is_int( $s['points'] ) ? $s['points'] : 0;
		++$t['n'];
		++$t[ $bucket ];
		$t['points']   += $points;
		$w[ $bucket ]  += $points;
		if ( 'done' === $bucket ) {
			$t['points_done'] += $points;
			// Finished with no points (DSP-152): brought in already done, say, and never sized.
			$t['unsized_done'] += is_int( $s['points'] ) ? 0 : 1;
		}
		if ( 'active' === $bucket && $s['claim'] ) {
			$t['holders'][] = helper_name( $s['claim']['agent'] );
		}
	}
	$t['holders'] = array_values( array_unique( $t['holders'] ) );
	// Weighted by points, or by cards when nothing has points. Also by cards when finished cards have no points
	// (DSP-152): by points they would count for nothing, and a project brought in mostly finished would read nearly
	// empty.
	$t['bar']    = $t['points'] && ! $t['unsized_done'] ? $w : array_intersect_key( $t, $w );
	$t['column'] = epic_column( $t );
	return $t;
}

/**
 * Unsized finished cards for a progress line (DSP-152): "1,880 finished cards have no points", or "" when every
 * finished card is sized, so the line says why the points done read low beside the cards done.
 */
function unsized_note( array $t ): string {
	$n = (int) $t['unsized_done'];
	/* translators: %s: how many finished cards have no points */
	return $n ? sprintf( _n( '%s finished card has no points', '%s finished cards have no points', $n, 'dispatch-theme' ), number_format_i18n( $n ) ) : '';
}

/** The main board's column for an epic: Done when every story is done, In progress once one started or finished. */
function epic_column( array $t ): string {
	if ( $t['n'] && $t['done'] === $t['n'] ) {
		return 'done';
	}
	return $t['active'] + $t['review'] + $t['done'] ? 'progress' : 'next';
}

/** "dispatch lead / dev 1" -> "dev 1": a helper is known by its own name on a card. */
function helper_name( string $agent ): string {
	$parts = explode( ' / ', $agent );
	return trim( end( $parts ) );
}

/**
 * The few lines that say what an epic is for: the paragraph after an "About this" line, else the first paragraph
 * after "What:", else the first paragraph; then its first two sentences, starting with a capital.
 */
function epic_about( ?string $body ): string {
	$body = str_replace( "\r\n", "\n", (string) $body );
	if ( preg_match( '/^[ \t]*About this[ \t]*:?[ \t]*$(.*)\z/msi', $body, $m ) ) {
		$body = $m[1];
	} elseif ( preg_match( '/\bWhat:(.*)\z/s', $body, $m ) ) {
		$body = $m[1];
	}
	$para = preg_split( '/\n[ \t]*\n/', trim( $body ) )[0] ?? '';
	$para = trim( preg_replace( '/\s+/u', ' ', $para ) );
	if ( preg_match( '/^(.+?[.!?]["\'”’)]*)(?:\s+(.+?[.!?]["\'”’)]*))?(?=\s|$)/u', $para, $m ) ) {
		$para = $m[1] . ( isset( $m[2] ) && '' !== $m[2] ? ' ' . $m[2] : '' );
	}
	return mb_strtoupper( mb_substr( $para, 0, 1 ) ) . mb_substr( $para, 1 ); // "What: the board ..." reads "The board ..." 
}

/** An epic's card data: the epic, its tally, its column and where it opens. */
function epic_summary( array $e, array $kids, ?string $standing = null ): array {
	$t = epic_tally( stories_under( $e['key'], $kids ) );
	return $e + array(
		'tally'    => $t,
		'column'   => $t['column'],
		'href'     => url( 'epic', $e['project'], (string) substr( $e['key'], strrpos( $e['key'], '-' ) + 1 ) ),
		'standing' => $standing === $e['key'],
	);
}

/** Stories in no epic: not epics, not waiting in the Inbox, not dropped. */
function loose_stories( array $all ): array {
	return array_values( array_filter( $all, fn( $s ) => ! $s['parent'] && 'epic' !== $s['type'] && ! in_array( $s['status'], array( 'inbox', 'wontdo' ), true ) ) );
}

/** The card for the stories in no epic yet, or null when there are none. */
function loose_summary( array $all, string $project ): ?array {
	$loose = loose_stories( $all );
	if ( ! $loose ) {
		return null;
	}
	$t = epic_tally( $loose );
	return array( 'key' => '', 'title' => __( 'Not in an epic yet', 'dispatch-theme' ), 'type' => 'epic', 'project' => $project, 'tally' => $t, 'column' => $t['column'], 'href' => url( 'epic', $project, 'none' ), 'standing' => false, 'loose' => true );
}

/** The main board of epics: the top-level epics in their columns, and the card for stories in no epic. */
function epics_board( array $all, array $project ): array {
	$tree  = epic_tree( $all );
	$cols  = array_fill_keys( array_keys( EPIC_COLUMNS ), array() );
	$count = 0;
	foreach ( $all as $s ) {
		if ( 'epic' === $s['type'] && ! $s['parent'] && 'wontdo' !== $s['status'] ) {
			$e                    = epic_summary( $s, $tree['kids'], $project['standing_epic'] ?? null );
			$cols[ $e['column'] ][] = $e;
			++$count;
		}
	}
	// Open epics in their place in the queue, which people set by dragging them on the board (DSP-226); the loose
	// stories' card, with no place, last.
	foreach ( array( 'next', 'progress' ) as $open ) {
		usort( $cols[ $open ], fn( $a, $b ) => ( $a['order'] ?? PHP_INT_MAX ) <=> ( $b['order'] ?? PHP_INT_MAX ) );
	}
	$loose = loose_summary( $all, $project['key'] );
	if ( $loose ) {
		$cols[ $loose['column'] ][] = $loose;
	}
	$stories = count( array_filter( $all, fn( $s ) => 'epic' !== $s['type'] && 'wontdo' !== $s['status'] ) );
	return array( 'epic_columns' => $cols, 'epic_count' => $count, 'story_count' => $stories );
}

/**
 * An epic's row opened in place (DSP-194): its stories not done yet, through its sub-epics, in four lanes (being
 * worked on, to check, blocked, next up), LANE_CARDS each with how many there are, and where its own board is.
 * $slug is the epic's number, or "none" for the stories in no epic. The board's area filter applies.
 */
function epic_lanes( Actor $actor, string $project_key, string $slug ): array {
	$project = Projects::get( $actor, $project_key );
	$all     = in_area( Stories::list( $actor, $project_key, array( 'board' => true ) ), board_area( $project ) );
	if ( 'none' === $slug ) {
		$stories = loose_stories( $all );
	} else {
		$key  = $project['key'] . '-' . (int) $slug;
		$tree = epic_tree( $all );
		if ( 'epic' !== ( $tree['by'][ $key ]['type'] ?? '' ) ) {
			/* translators: %s: a story's key */
			throw new Error( 'not_found', sprintf( __( '%s is not an epic of this project.', 'dispatch-theme' ), $key ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error page escapes it
		}
		$stories = stories_under( $key, $tree['kids'] );
	}
	$lanes = array_fill_keys( array( 'active', 'review', 'blocked', 'ready' ), array() );
	foreach ( $stories as $s ) {
		$lane = EPIC_BUCKETS[ $s['status'] ] ?? '';
		if ( isset( $lanes[ $lane ] ) ) {
			$lanes[ $lane ][] = $s;
		}
	}
	return array(
		'view'  => 'epiclanes',
		'title' => '',
		'href'  => url( 'epic', $project['key'], 'none' === $slug ? 'none' : (string) (int) $slug ),
		'lanes' => array_map( fn( $l ) => array( 'total' => count( $l ), 'cards' => array_slice( $l, 0, LANE_CARDS ) ), $lanes ),
	);
}

/**
 * One epic's board (/p/KEY/e/22/), or the board of stories in no epic (/p/KEY/e/none/): its stories in five columns,
 * its sub-epics as epic cards in the column their own stories give them, the breadcrumbs up to the project, and each
 * Ready card's place in the project's queue (so dragging within Ready reorders the whole queue correctly). Anything
 * but an epic of this project is not here.
 */
function epic_board( Actor $actor, string $project_key, string $slug ): array {
	$project = Projects::get( $actor, $project_key );
	$all     = Stories::list( $actor, $project_key, array( 'board' => true ) );
	$tree    = epic_tree( $all );
	$area    = board_area( $project );
	$crumbs  = array();
	if ( 'none' === $slug ) {
		$epic   = loose_summary( $all, $project['key'] ) ?? array( 'key' => '', 'title' => __( 'Not in an epic yet', 'dispatch-theme' ), 'project' => $project['key'], 'tally' => epic_tally( array() ), 'column' => 'next', 'loose' => true );
		$pieces = loose_stories( $all );
		$about  = __( 'Stories from before every story had to be in an epic. Their lead puts each one in the epic it belongs to.', 'dispatch-theme' );
	} else {
		$key = $project['key'] . '-' . (int) $slug;
		$row = $tree['by'][ $key ] ?? Stories::shape( Stories::row( $actor, $key ) ); // a missing one is a plain not-found
		if ( 'epic' !== $row['type'] ) {
			/* translators: 1: a story's key, 2: its type, like bug */
			$why = sprintf( __( '%1$s is a %2$s, not an epic, so it has no board. Its page is at /s/%1$s/.', 'dispatch-theme' ), $key, $row['type'] );
			throw new Error( 'not_found', $why, 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error page escapes it
		}
		$epic   = epic_summary( $row, $tree['kids'], $project['standing_epic'] ?? null );
		$pieces = array_values( array_filter( $tree['kids'][ $key ] ?? array(), fn( $s ) => 'wontdo' !== $s['status'] ) );
		$about  = epic_about( $row['body'] );
		for ( $up = $row['parent']; $up && isset( $tree['by'][ $up ] ) && count( $crumbs ) < Stories::EPIC_LEVELS; $up = $tree['by'][ $up ]['parent'] ) {
			array_unshift( $crumbs, epic_summary( $tree['by'][ $up ], array() ) );
		}
	}
	$cols = array_fill_keys( EPIC_BOARD_COLUMNS, array() );
	$subs = array_fill_keys( EPIC_BOARD_COLUMNS, array() );
	$to   = array( 'next' => 'ready', 'progress' => 'active', 'done' => 'done' );
	foreach ( $pieces as $s ) {
		if ( 'epic' === $s['type'] ) {
			$sub                             = epic_summary( $s, $tree['kids'], $project['standing_epic'] ?? null );
			$subs[ $to[ $sub['column'] ] ][] = $sub;
		} elseif ( isset( EPIC_BUCKETS[ $s['status'] ] ) && ( '' === $area || in_array( $area, $s['areas'], true ) ) ) {
			$cols[ EPIC_BUCKETS[ $s['status'] ] ][] = $s;
		}
	}
	usort( $cols['done'], fn( $a, $b ) => strcmp( (string) $b['closed_at'], (string) $a['closed_at'] ) );
	$places = array();
	foreach ( \Dispatch\Service\Queue::queue( $actor, $project['key'] ) as $i => $q ) {
		$places[ $q['key'] ] = $i + 1;
	}
	$more = more_cards( $actor, $project['key'], $cols, array( 'in_epic' => true, 'places' => $places ) );
	if ( $more ) {
		return $more;
	}
	$cols['done'] = drawn_first( $actor, $project['key'], $cols['done'] );
	return array(
		'view'    => 'epic',
		// The epic's records (DSP-233's experiments, DSP-249), each linked to its page.
		'records'     => 'none' === $slug ? array() : \Dispatch\Service\Records::list( $actor, $project['key'], array( 'epic' => $project['key'] . '-' . (int) $slug, 'limit' => \Dispatch\Service\Records::LIST_MAX ) ),
		'read_only'   => null !== Projects::friend_only( $actor, Projects::row( $actor, $project['key'] ) ),
		'title'   => $epic['title'],
		'project' => $project,
		'epic'    => $epic,
		'about'   => $about,
		'crumbs'  => $crumbs,
		'columns' => $cols,
		'subs'    => $subs,
		'places'  => $places,
		'area'    => $area,
	);
}

/** Every one of a project's records, a page of LIST_MAX at a time, as the list gives them. */
function all_records( Actor $actor, string $project ): array {
	$out  = \Dispatch\Service\Records::list( $actor, $project, array( 'limit' => \Dispatch\Service\Records::LIST_MAX ) );
	$rows = $out['records'];
	while ( isset( $out['next_offset'] ) ) {
		$out  = \Dispatch\Service\Records::list( $actor, $project, array( 'limit' => \Dispatch\Service\Records::LIST_MAX, 'offset' => $out['next_offset'] ) );
		$rows = array_merge( $rows, $out['records'] );
	}
	return array( 'records' => $rows ) + $out;
}

/**
 * The records page (DSP-252): every record, for the table to sort and filter in the browser, with the project's type,
 * statuses and fields; its settings for the owner (DSP-253).
 */
function records_screen( Actor $actor, string $project ): array {
	$row  = Projects::row( $actor, $project );
	$list = all_records( $actor, $project );
	return array(
		'view'      => 'records',
		'title'     => \Dispatch\Service\Records::plural( $row ),
		'project'   => Projects::get( $actor, $project ),
		'type'      => $list['type'],
		'plural'    => \Dispatch\Service\Records::plural( $row ),
		'statuses'  => $list['statuses'],
		'fields'    => $list['fields'],
		'records'   => $list['records'],
		'tracking'  => (bool) (int) $row['tracking'],
		'read_only' => null !== Projects::friend_only( $actor, $row ),
		'can_set'   => Projects::owns( $actor, (int) $row['id'] ),
	);
}

/** One record's page (DSP-252): its gallery, fields, notes and what sits under it. */
function record_screen( Actor $actor, string $project, int $number ): array {
	$row = Projects::row( $actor, $project );
	$r   = \Dispatch\Service\Records::get( $actor, $project, $number );
	return array(
		'view'      => 'record',
		'title'     => "{$r['id']} {$r['title']}",
		'project'   => Projects::get( $actor, $project ),
		'record'    => $r,
		'plural'    => \Dispatch\Service\Records::plural( $row ),
		'statuses'  => \Dispatch\Service\Records::statuses( $row ),
		'fields'    => \Dispatch\Service\RecordFields::shape( \Dispatch\Service\RecordFields::of( (int) $row['id'] ) ),
		'parent'    => $r['parent'] ? \Dispatch\Service\Records::get( $actor, $project, \Dispatch\Service\Records::number( $r['parent'] ) )['title'] : null,
		'read_only' => null !== Projects::friend_only( $actor, $row ),
	);
}

/**
 * A project's records as CSV (DSP-254), every field a column, for Schedule A and a published catalogue: number, title,
 * status, parent, then the fields in order, then how many files. Sent and stopped.
 */
function records_csv( Actor $actor, string $project ): void {
	$row  = Projects::row( $actor, $project );
	$list = all_records( $actor, $project );
	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $row['pkey'] . '-' . strtolower( \Dispatch\Service\Records::plural( $row ) ) . '-' . gmdate( 'Y-m-d' ) . '.csv"' );
	header( 'X-Content-Type-Options: nosniff' );
	$out = fopen( 'php://output', 'w' );
	fwrite( $out, "\xEF\xBB\xBF" ); // a BOM, so spreadsheets read it as UTF-8
	foreach ( records_csv_rows( $list ) as $line ) {
		fputcsv( $out, $line, ',', '"', '' );
	}
	fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit;
}

/** The CSV's rows: the header, then each record; a value that would start a spreadsheet formula gets a ' first. */
function records_csv_rows( array $list ): array {
	$cell = fn( $v ) => preg_match( '/^[=+\-@\t\r]/', (string) $v ) ? "'" . $v : (string) $v;
	$rows = array( array_merge( array( 'Number', 'Title', 'Status', 'Under' ), array_column( $list['fields'], 'label' ), array( 'Files' ) ) );
	foreach ( $list['records'] as $r ) {
		$f      = (array) $r['fields'];
		$rows[] = array_map( $cell, array_merge( array( $r['id'], $r['title'], $r['status'], (string) $r['parent'] ), array_map( fn( $d ) => $f[ $d['slug'] ] ?? '', $list['fields'] ), array( (string) $r['files'] ) ) );
	}
	return $rows;
}
