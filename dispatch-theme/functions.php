<?php
/**
 * The Dispatch theme: the screens a person uses to see what the agents are doing. Every page is behind the login
 * (the lockdown mu-plugin) and reads through the Dispatch plugin's service layer, as the agents do.
 *
 *   /                      the projects
 *   /p/MW3/                the board of epics (DSP-72); /p/MW3/?view=all every story at once, the flat board
 *   /p/MW3/e/22/           one epic's own board of stories; /p/MW3/e/none/ the stories not in an epic yet
 *   /p/MW3/docs/           the docs; /p/MW3/docs/vision/ one doc
 *   /p/MW3/notes/          the notes
 *   /p/MW3/questions/      the questions for the owner, open first
 *   /p/MW3/downloads/      the files agents need the owner to fetch, waiting first (DSP-159)
 *   /p/MW3/core-memory/    the project's Dispatch core memory, the rules every agent must keep (DSP-167)
 *   /p/MW3/presets/        its owner's core memory presets, to edit and add to the project (DSP-169)
 *   /s/MW3-12/             one story with its timeline
 *   /memory/               a project's memories, shared by every agent on it, to review (DSP-87, DSP-173)
 *   /guide/                the guide for agents (also GET /wp-json/dispatch/v1/docs, and the get_guide tool)
 *   /setup/                leads to your Dispatch home in the back end, where computers are set up now (DSP-78)
 *
 * The login page wears the same look: login.php (DSP-74); so does the back end: admin.php and admin.css (DSP-79).
 */

namespace DispatchTheme;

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
const ROUTES_VERSION = '12';

add_action( 'init', __NAMESPACE__ . '\\routes' );
add_filter( 'query_vars', fn( $v ) => array_merge( $v, array( 'dispatch_view', 'dispatch_project', 'dispatch_key', 'dispatch_slug' ) ) );
add_action( 'template_redirect', __NAMESPACE__ . '\\handle_post', 5 );
add_filter( 'template_include', __NAMESPACE__ . '\\template', 99 );
add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\\assets' );
add_action( 'after_setup_theme', fn() => add_theme_support( 'title-tag' ) );
add_filter( 'show_admin_bar', '__return_false' );

// The login page, lost and reset password, in Dispatch's look. wp-login.php loads this file too, as it loads every
// active theme's functions.php.
require __DIR__ . '/login.php';

// The back end in the same look (DSP-79): the stylesheet, the bar and the footer. The back end loads this file too.
require __DIR__ . '/admin.php';

/** The stylesheet, and the script every change goes through, with what it needs to call the abilities. */
function assets(): void {
	wp_enqueue_style( 'dispatch', get_stylesheet_uri(), array(), asset_version( '/style.css' ) );
	wp_enqueue_script( 'dispatch', get_template_directory_uri() . '/assets/js/dispatch.js', array(), asset_version( '/assets/js/dispatch.js' ), array( 'in_footer' => true ) );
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
	add_rewrite_rule( "^p/$p/transcripts/?$", 'index.php?dispatch_view=transcripts&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/transcripts/([0-9]+)/?$", 'index.php?dispatch_view=transcript&dispatch_project=$matches[1]&dispatch_slug=$matches[2]', 'top' );
	add_rewrite_rule( "^p/$p/questions/?$", 'index.php?dispatch_view=questions&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/calibration/?$", 'index.php?dispatch_view=calibration&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/ideas/?$", 'index.php?dispatch_view=ideas&dispatch_project=$matches[1]', 'top' );
	add_rewrite_rule( "^p/$p/downloads/?$", 'index.php?dispatch_view=downloads&dispatch_project=$matches[1]', 'top' );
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
				$mine   = Projects::list( $actor );
				$others = Projects::others( $actor );
				// Each card's Ideas link says how many are left to sort (DSP-162).
				$left   = \Dispatch\Service\Ideas::left_for( array_column( array_merge( $mine, $others ), 'key' ) );
				return array( 'view' => 'projects', 'title' => 'Projects', 'projects' => $mine, 'others' => $others, 'ideas_left' => $left, 'has_keys' => (bool) \Dispatch\AgentKeys::list( $actor->user_id ) );
			case 'board':
				if ( isset( $_GET['every_part'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- a part of the list of every story, fetched into the board
					return array( 'view' => 'every', 'title' => '', 'part' => 'rows' === $_GET['every_part'] ? 'rows' : 'section' ) + every_story( $actor, $args['project'], 'rows' === $_GET['every_part'] ); // phpcs:ignore WordPress.Security.NonceVerification
				}
				$brief = Briefing::get( $actor, $args['project'] );
				$area  = board_area( $brief['project'] );
				[ $release, $in ] = board_release( $brief['project']['key'] );
				$list  = Stories::list( $actor, $args['project'], array( 'board' => true ) );
				// Who's on what from the board's own cards, every agent: the short briefing is trimmed to its size.
				$brief['team'] = \Dispatch\Service\Team::from( $list );
				$all   = in_release( in_area( $list, $area ), $in );
				if ( 'epics' === board_view( $args['view'] ?? '' ) ) {
					return array( 'view' => 'board', 'mode' => 'epics', 'title' => $brief['project']['name'], 'brief' => $brief, 'sharing' => Projects::sharing( $actor, $args['project'] ), 'every' => every_story( $actor, $args['project'] ) ) + epics_board( $all, $brief['project'] );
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
				return array( 'view' => 'board', 'mode' => 'all', 'title' => $brief['project']['name'], 'brief' => $brief, 'columns' => $cols, 'area' => $area, 'release' => $release, 'sharing' => Projects::sharing( $actor, $args['project'] ), 'every' => every_story( $actor, $args['project'] ) );
			case 'epic':
				return epic_board( $actor, $args['project'], $args['slug'] );
			case 'story':
				$story = Stories::get( $actor, $args['key'] );
				$checklist = 'review' === $story['status'] ? \Dispatch\Service\Docs::review_checklist( (int) Stories::row( $actor, $story['key'] )['project_id'] ) : ''; // DSP-33
				return array( 'view' => 'story', 'title' => "{$story['key']} {$story['title']}", 'story' => $story, 'can_mark' => $actor->can( \Dispatch\Roles::MANAGE ), 'checklist' => $checklist, 'project' => Projects::get( $actor, $story['project'] ), 'moves' => moves_from( $story ), 'known_versions' => \Dispatch\Service\Knowledge::versions( $actor, $story['key'] ) );
			case 'docs':
				return array( 'view' => 'docs', 'title' => 'Docs', 'project' => Projects::get( $actor, $args['project'] ), 'docs' => Docs::list( $actor, $args['project'] ) );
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
				return array( 'view' => 'memory', 'title' => null === $review ? 'Memories' : "{$review['project']} memories", 'review' => $review, 'projects' => null === $review ? \Dispatch\Service\Memory::projects( $actor ) : array() );
			case 'guide':
				$actor->must( \Dispatch\Roles::READ, 'read the guide' );
				return array( 'view' => 'guide', 'title' => 'Guide', 'markdown' => \Dispatch\Guide::markdown() );
			case 'notes':
				return array( 'view' => 'notes', 'title' => 'Notes', 'project' => Projects::get( $actor, $args['project'] ), 'notes' => Notes::recent( $actor, $args['project'], 100 ) );
			case 'transcripts': // DSP-107
				$q = isset( $_GET['q'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['q'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a search
				return array( 'view' => 'transcripts', 'title' => 'Transcripts', 'project' => Projects::get( $actor, $args['project'] ), 'can_switch' => $actor->is_owner(), 'q' => $q, 'hits' => '' !== $q ? \Dispatch\Service\Transcripts::search( $actor, $args['project'], $q ) : null ) + \Dispatch\Service\Transcripts::list( $actor, $args['project'] );
			case 'transcript':
				$t = \Dispatch\Service\Transcripts::get( $actor, $args['project'], (int) $args['slug'] );
				return array( 'view' => 'transcript', 'title' => 'Transcript ' . $t['id'], 'project' => Projects::get( $actor, $args['project'] ), 'transcript' => $t );
			case 'calibration': // DSP-42
				return array( 'view' => 'calibration', 'title' => 'Calibration', 'project' => Projects::get( $actor, $args['project'] ), 'plan' => plan_view( $actor ) ) + Calibration::get( $actor, $args['project'] );
			case 'ideas': // DSP-155; ?list shows every idea to read, filtered by ?group and ?state (DSP-161)
				$get = fn( string $k ) => isset( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- filters
				$all = isset( $_GET['list'] ); // phpcs:ignore WordPress.Security.NonceVerification -- a view
				return array( 'view' => 'ideas', 'title' => 'Ideas', 'project' => Projects::get( $actor, $args['project'] ), 'ideas' => \Dispatch\Service\Ideas::page( $actor, $args['project'] ), 'list' => $all ? \Dispatch\Service\Ideas::list( $actor, $args['project'], $get( 'group' ), $get( 'state' ) ) : null );
			case 'releases': // DSP-41
				return array( 'view' => 'releases', 'title' => 'Releases', 'project' => Projects::get( $actor, $args['project'] ), 'releases' => Releases::list( $actor, $args['project'] ), 'can_ship' => $actor->can( \Dispatch\Roles::MANAGE ) );
			case 'authorize': // DSP-84: the Claude app asks to connect
				$actor->must( \Dispatch\Roles::WRITE, 'connect an app' );
				$q = oauth_params( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification -- shown, not acted on
				$c = \Dispatch\OAuth::check( $q );
				$error = isset( $_GET['oauth_error'] ) ? sanitize_text_field( wp_unslash( $_GET['oauth_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
				$typed = isset( $_GET['oauth_name'] ) ? sanitize_text_field( wp_unslash( $_GET['oauth_name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
				return array( 'view' => 'authorize', 'title' => 'Connect ' . $c['name'], 'client' => $c, 'params' => $q, 'error' => $error, 'name' => '' !== $typed ? $typed : \Dispatch\OAuth::suggest_name( $actor->user_id, $c['name'] ) );
			case 'downloads': // DSP-159
				return array( 'view' => 'downloads', 'title' => 'Downloads', 'project' => Projects::get( $actor, $args['project'] ), 'downloads' => \Dispatch\Service\Questions::list( $actor, $args['project'], 'all', null, 'download' ), 'can_answer' => Projects::owns_key( $actor, $args['project'] ) );
			case 'core_memory': // DSP-167
				return array( 'view' => 'core-memory', 'title' => 'Core memory', 'project' => Projects::get( $actor, $args['project'] ), 'memory' => \Dispatch\Service\CoreMemory::page( $actor, $args['project'] ) );
			case 'presets': // DSP-169
				return array( 'view' => 'presets', 'title' => 'Presets', 'project' => Projects::get( $actor, $args['project'] ), 'page' => \Dispatch\Service\CorePresets::page( $actor, $args['project'] ) );
			case 'questions':
				return array( 'view' => 'questions', 'title' => 'Questions', 'project' => Projects::get( $actor, $args['project'] ), 'questions' => \Dispatch\Service\Questions::list( $actor, $args['project'] ), 'can_answer' => Projects::owns_key( $actor, $args['project'] ) );
		}
		return array( 'view' => 'error', 'title' => 'Not here', 'status' => 404, 'message' => "There's nothing at this address." );
	} catch ( Error $e ) {
		return array( 'view' => 'error', 'title' => 'Not here', 'status' => $e->status, 'message' => $e->getMessage() );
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
	if ( 'attachment' === get_query_var( 'dispatch_view' ) ) {
		// A story's file (DSP-43), sent by Dispatch to someone who can see the story; a refusal shows as a page.
		try {
			\Dispatch\Service\Attachments::send( Actor::current(), (int) get_query_var( 'dispatch_slug' ) );
		} catch ( Error $e ) {
			status_header( $e->status );
			wp_die( esc_html( $e->getMessage() ), 'Not here', array( 'response' => $e->status ) );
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
		return $again( 'The page was open too long; press Allow again.' );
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
		return array( 'error' => 'The page was open too long; make it again.' ) + $typed;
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
		return array( 'sharing_error' => 'The page was open too long; try again.' );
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
				return array( 'sharing_done' => "$project is private now: only the people on its list and the owner see it." );
			case 'shared':
				Projects::update( $actor, $project, array( 'private' => false ) );
				return array( 'sharing_done' => "$project is shared now: everyone with a Dispatch account sees it." );
			case 'add':
				$p = Projects::share( $actor, $project, $person );
				return array( 'sharing_done' => "$name is on $project's list now." . ( $p['private'] ? ( $owner ? ' As the owner, they see every project anyway.' : ' They can see it.' ) : ' It is shared, so everyone sees it anyway.' ) );
			case 'remove':
				$p = Projects::share( $actor, $project, $person, true );
				return array( 'sharing_done' => "$name is off $project's list." . ( $p['private'] ? ( $owner ? ' As the owner, they still see every project.' : " They don't see it any more." ) : ' It is shared, so they still see it.' ) );
		}
		return array( 'sharing_error' => "That isn't something this form does." );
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
		return array( 'attach_error' => 'The page was open too long; attach it again.' );
	}
	try {
		if ( ! $file || UPLOAD_ERR_NO_FILE === (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			throw new Error( 'invalid', 'Choose a file to attach.', 400 );
		}
		if ( in_array( (int) $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			throw new Error( 'too_big', 'The file is bigger than this server takes in one go.', 413 );
		}
		if ( UPLOAD_ERR_OK !== (int) $file['error'] || ! is_readable( (string) $file['tmp_name'] ) || (int) filesize( $file['tmp_name'] ) > \Dispatch\Service\Attachments::MAX_BYTES ) {
			throw new Error( 'invalid', 'The file didn\'t arrive whole, or is over ' . \Dispatch\Service\Attachments::size( \Dispatch\Service\Attachments::MAX_BYTES ) . '.', 400 );
		}
		$a = \Dispatch\Service\Attachments::add( Actor::current(), $key, (string) $file['name'], (string) file_get_contents( $file['tmp_name'] ), (string) ( $post['body'] ?? '' ) );
		return array( 'attach_done' => "Attached {$a['name']} ({$a['size']})." );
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
		return array( 'low_bound_error' => 'The page was open too long; try again.' );
	}
	try {
		$s = Calibration::mark_low_bound( Actor::current(), $key, 'yes' === ( $post['low'] ?? '' ), (string) ( $post['note'] ?? '' ) );
		return array( 'low_bound_done' => $s['low_bound'] ? 'Its time is a low bound now: left out of the calibration figures.' : 'Its time counts in the calibration figures again.' );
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
		return array( 'idea_error' => 'The page was open too long; try again.' );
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
			return array( 'idea_done' => "Restored: \"{$i['title']}\" is back to sort." );
		}
		if ( 'idea_undo' === $form ) {
			$i = $ideas::undo( $actor, $project );
			return array( 'idea_done' => "Undone: \"{$i['title']}\" is back to sort." );
		}
		$choice = (string) ( $post['choice'] ?? '' );
		$i      = $ideas::choose( $actor, $project, (int) ( $post['number'] ?? 0 ), $choice, (string) ( $post['note'] ?? '' ) );
		$said   = array( 'yes' => 'Yes', 'later' => 'Later', 'no' => 'No' )[ $i['state'] ] ?? $i['state'];
		$story  = 'yes' === $i['state'] && $i['story'] ? " It is {$i['story']} in the Inbox now." : '';
		return array( 'idea_done' => "$said: \"{$i['title']}\".$story" );
	} catch ( Error $e ) {
		return array( 'idea_error' => $e->getMessage() );
	}
}

/** A plan reading from the calibration page's form (DSP-157), as the owner. Returns plan_done or plan_error. */
function plan_reading( array $post ): array {
	if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', 'dispatch_plan_reading' ) ) {
		return array( 'plan_error' => 'The page was open too long; add it again.' );
	}
	try {
		$r = \Dispatch\Service\Plan::record( Actor::current(), array_intersect_key( $post, array_flip( array( 'plan', 'reset_at', 'read_at', 'percent', 'machines', 'how', 'notes' ) ) ) );
		return array( 'plan_done' => 'Added. ' . \Dispatch\Service\Plan::line( $r ) );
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
		return array( 'release_error' => 'The page was open too long; try again.' );
	}
	$name = (string) ( $post['name'] ?? '' );
	try {
		switch ( $post['do'] ?? '' ) {
			case 'ship':
				$r = Releases::ship( Actor::current(), $project, $name );
				return array( 'release_done' => "{$r['name']} is shipped: " . count( $r['stories'] ) . ' ' . ( 1 === count( $r['stories'] ) ? 'story' : 'stories' ) . ' went out.' );
			case 'notes':
				$r = Releases::set_notes( Actor::current(), $project, $name, (string) ( $post['notes'] ?? '' ) );
				return array( 'release_done' => $r['drafted'] ? "{$r['name']}'s notes are drafted from its stories again." : "{$r['name']}'s notes are saved." );
		}
		return array( 'release_error' => "That isn't something this form does." );
	} catch ( Error $e ) {
		return array( 'release_error' => $e->getMessage() );
	}
}

/** Adds the story; returns the query args the board shows: added=KEY, or error=message. */
function quick_add( string $project, array $post ): array {
	if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', "dispatch_add_$project" ) ) {
		return array( 'error' => 'The page was open too long; add it again.' );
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
		$out[] = array( 'check_out', 'active', 'ready' === $st ? 'Check it out (start work)' : 'Check it out again', array() );
	}
	if ( in_array( $st, array( 'active', 'paused' ), true ) ) {
		$out[] = array( 'check_in', 'review', 'Check in: done', array( 'how' => 'done' ) );
		if ( 'active' === $st ) {
			$out[] = array( 'check_in', 'paused', 'Check in: pause', array( 'how' => 'pause' ) );
		}
		$out[] = array( 'check_in', 'ready', 'Check in: hand back', array( 'how' => 'hand_back' ) );
	}
	foreach ( \Dispatch\Service\Workflow::MOVES[ $st ] ?? array() as $to ) {
		if ( in_array( $st, array( 'active', 'paused' ), true ) && in_array( $to, array( 'review', 'paused' ), true ) ) {
			continue; // check in covers these
		}
		$out[] = array( 'move', $to, 'review' === $st && 'paused' === $to ? 'Send it back (say what is missing)' : 'Move to ' . STATUS_LABELS[ $to ], array( 'to' => $to ) );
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
		case 'downloads':
			return home_url( "/p/$a/downloads/" );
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
		return null === $s['working_minutes'] || $s['untimed'] ? null : 'not measured';
	}
	return token_line( $t );
}

/** One kind of a story's measured tokens, in a line. */
function token_line( array $t ): string {
	$n = fn( $v ) => $v >= 1000000 ? round( $v / 1000000, 1 ) . 'M' : ( $v >= 1000 ? round( $v / 1000 ) . 'k' : (string) $v );
	return sprintf( '%s output, %s input, %s cache written, %s cache read (%d %s%s)%s', $n( $t['output'] ), $n( $t['input'] ), $n( $t['cache_write'] ), $n( $t['cache_read'] ),
		$t['stretches'], 1 === $t['stretches'] ? 'stretch' : 'stretches', $t['models'] ? ', ' . implode( ', ', $t['models'] ) : '', $t['uncertain'] ? ', uncertain' : '' );
}

/**
 * What Dispatch itself took of a story's tokens (DSP-100): its calls and results, the skill and its tool definitions,
 * as the hook estimates them. Nothing when no stretch counted it.
 */
function dispatch_share( array $s ): ?string {
	$d = $s['tokens']['dispatch'] ?? null;
	return null === $d ? null : sprintf( 'about %s tokens (estimated from the transcript)', number_format( $d ) );
}

/**
 * A story's test runs (DSP-120), for its facts: "5 runs, 42m (dev 4, 30m; review 1, 12m); whole suite passed Dec 2 by
 * dispatch dev 1 (dev, 12m)". Null when the hook found none.
 */
function test_line( ?array $t ): ?string {
	if ( ! $t ) {
		return null;
	}
	$runs = fn( int $n ) => $n . ( 1 === $n ? ' run' : ' runs' );
	$line = $runs( $t['runs'] ) . ', ' . minutes( $t['minutes'] );
	if ( $t['review']['runs'] ) {
		$line .= ' (dev ' . $t['dev']['runs'] . ', ' . minutes( $t['dev']['minutes'] ) . '; review ' . $t['review']['runs'] . ', ' . minutes( $t['review']['minutes'] ) . ')';
	}
	if ( ! empty( $t['waiting_minutes'] ) ) {
		$line .= ', ' . minutes( $t['waiting_minutes'] ) . ' of it waiting with nothing else on';
	}
	$w = $t['whole_passed'];
	return $line . ( $w ? '; whole suite passed ' . when( $w['at'] ) . ' by ' . $w['agent'] . ' (' . $w['kind'] . ', ' . minutes( $w['minutes'] ) . ')' : ( $t['whole_runs'] ? '; no whole-suite run known to have passed' : '; filtered runs only' ) );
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
	$count = fn( int $n, string $one, string $many ) => number_format( $n ) . ' ' . ( 1 === $n ? $one : $many );
	$over  = $c['stretches_over_budget'] ? '; ' . number_format( $c['stretches_over_budget'] ) . ' over it' : '';
	return sprintf( 'Dispatch costs about %s tokens a stretch (budget %s%s) and %s a story, over %s and %s.', number_format( $c['per_stretch'] ), number_format( $c['budget'] ),
		$over, number_format( $c['per_story'] ), $count( $c['stretches'], 'stretch', 'stretches' ), $count( $c['stories'], 'story', 'stories' ) );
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
		$w['waiting_for_review_minutes'] ? minutes( $w['waiting_for_review_minutes'] ) . ' waiting for review' : null,
		$w['blocked_minutes'] ? minutes( $w['blocked_minutes'] ) . ' blocked' : null,
	) );
	$tests = ! empty( $w['waiting_on_tests_minutes'] ) ? ', including ' . minutes( $w['waiting_on_tests_minutes'] ) . ' waiting on tests' : '';
	return minutes( $w['minutes'] ) . $tests . ( $waits ? ', plus ' . implode( ' and ', $waits ) : '' );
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
	$parts = array( $rescoped . ' re-scoped (counted at their new size)' );
	if ( null !== $misestimated ) {
		$parts[] = $misestimated . ' mis-estimated (under half or over twice their size\'s typical time)';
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
	$line = null === $m['total']
		? size_text( $m['done'], $m['unit'] ) . ' done'
		: number_format( (float) $m['done'], floor( (float) $m['done'] ) === (float) $m['done'] ? 0 : 2 ) . ' of ' . size_text( $m['total'], $m['unit'] ) . ' done, ' . number_format( (float) $m['left'], floor( (float) $m['left'] ) === (float) $m['left'] ? 0 : 2 ) . ' left';
	$line .= null === $m['rate_per_hour'] ? '; no rate until a finished story has a size.' : '; ' . size_text( $m['rate_per_hour'], $m['unit'] ) . ' an hour of wall clock.';
	$f = $m['finish'];
	if ( $f && $f['date'] ) {
		$range = $f['earliest'] ? ' (' . day( $f['earliest'] ) . ' to ' . ( $f['latest'] ? day( $f['latest'] ) : 'no latest date yet' ) . ')' : ' (a range after two full weeks of work)';
		$line .= ' Finish about ' . day( $f['date'] ) . $range . '.';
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
	return '<svg class="burndown" viewBox="0 0 600 200" role="img" aria-label="' . esc_attr( 'Burndown: ' . size_text( $last['left'], $m['unit'] ) . ' left' ) . '">'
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
 * Which board the person sees at /p/KEY/: "epics" (the default) or "all" (the flat board). Asking for one with
 * ?view= remembers it for that person, so the next visit opens the same way.
 */
function board_view( string $asked ): string {
	$user = get_current_user_id();
	if ( in_array( $asked, array( 'epics', 'all' ), true ) ) {
		if ( $user && get_user_meta( $user, 'dispatch_board_view', true ) !== $asked ) {
			update_user_meta( $user, 'dispatch_board_view', $asked );
		}
		return $asked;
	}
	return $user && 'all' === get_user_meta( $user, 'dispatch_board_view', true ) ? 'all' : 'epics';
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
	return $n ? number_format( $n ) . ' finished ' . ( 1 === $n ? 'card has' : 'cards have' ) . ' no points' : '';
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
	return array( 'key' => '', 'title' => 'Not in an epic yet', 'type' => 'epic', 'project' => $project, 'tally' => $t, 'column' => $t['column'], 'href' => url( 'epic', $project, 'none' ), 'standing' => false, 'loose' => true );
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
	$loose = loose_summary( $all, $project['key'] );
	if ( $loose ) {
		$cols[ $loose['column'] ][] = $loose;
	}
	$stories = count( array_filter( $all, fn( $s ) => 'epic' !== $s['type'] && 'wontdo' !== $s['status'] ) );
	return array( 'epic_columns' => $cols, 'epic_count' => $count, 'story_count' => $stories );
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
		$epic   = loose_summary( $all, $project['key'] ) ?? array( 'key' => '', 'title' => 'Not in an epic yet', 'project' => $project['key'], 'tally' => epic_tally( array() ), 'column' => 'next', 'loose' => true );
		$pieces = loose_stories( $all );
		$about  = 'Stories from before every story had to be in an epic. Their lead puts each one in the epic it belongs to.';
	} else {
		$key = $project['key'] . '-' . (int) $slug;
		$row = $tree['by'][ $key ] ?? Stories::shape( Stories::row( $actor, $key ) ); // a missing one is a plain not-found
		if ( 'epic' !== $row['type'] ) {
			throw new Error( 'not_found', "$key is a {$row['type']}, not an epic, so it has no board. Its page is at /s/$key/.", 404 );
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
