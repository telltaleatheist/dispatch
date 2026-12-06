<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\Roles;

/**
 * A story's links to its work (DSP-38): the commits, branches, PRs, releases, issues, test results and plain URLs, so a
 * reviewer is one click from the change. A short target on GitHub (a commit's hash, #12) is taken as in the project's
 * first watched GitHub repo (github_repos, DSP-37), or written owner/name@hash, owner/name#12 to name another.
 * The links table is the one blocked-by links (DSP-27) and automatic commit links (DSP-40) share.
 */
final class Links {

	/** The kinds a link can be, with what each takes. */
	const KINDS = array(
		'commit'  => 'a commit: its hash (7 to 40 hex), owner/name@hash or its GitHub URL',
		'branch'  => 'a branch: its name, owner/name:name or its GitHub URL',
		'pr'      => 'a pull request: #12, owner/name#12 or its GitHub URL',
		'issue'   => 'an issue: #12, owner/name#12 or its GitHub URL',
		'release' => 'a release: its tag, owner/name@tag or its GitHub URL',
		'test'    => 'a test result: a URL, or the result in a line (bin/test exit 0, 384 tests)',
		'url'     => 'any other page: its http(s) URL',
		// DSP-27: the story waits on another, which has to be finished (Done or Won't do) before this one can start.
		'blocked_by' => 'the story it waits on: its key, like DSP-12',
	);

	/** A story's statuses that count as finished, for a story waiting on it. */
	const FINISHED = array( 'done', 'wontdo' );

	/** The most links one story keeps. */
	const MAX = 100;

	/**
	 * Adds a link to a story, or (remove) takes it off. The same link added twice is kept once, its note updated.
	 * Returns the story's links.
	 */
	public static function link( Actor $actor, string $key, string $kind, string $target, string $note = '', bool $remove = false ): array {
		$actor->must( Roles::WRITE, 'link stories to their work' );
		$story = Stories::row( $actor, $key );
		$skey  = "{$story['pkey']}-{$story['number']}";
		$kind  = strtolower( trim( $kind ) );
		if ( ! isset( self::KINDS[ $kind ] ) ) {
			throw new Error( 'invalid', "A link is one of: " . implode( ', ', array_keys( self::KINDS ) ) . '.', 400 );
		}
		$target = self::clean( $kind, $target );
		if ( 'blocked_by' === $kind ) {
			return self::wait( $actor, $story, $skey, $target, trim( $note ), $remove );
		}
		$where  = array( 'story_id' => (int) $story['id'], 'kind' => $kind, 'target' => $target );
		$id     = (int) Db::value( 'SELECT id FROM {links} WHERE story_id = %d AND kind = %s AND target = %s', $where['story_id'], $kind, $target );
		if ( 'release' === $kind && ( $remove ? $id : ! $id ) ) {
			Releases::can_change( (int) $story['project_id'], $target, $skey ); // DSP-41: a shipped release stays as it went out
		}
		if ( $remove ) {
			if ( ! $id ) {
				throw new Error( 'not_found', "$skey has no $kind link $target.", 404 );
			}
			Db::delete( 'links', array( 'id' => $id ) );
		} elseif ( $id ) {
			Db::update( 'links', array( 'note' => mb_substr( trim( $note ), 0, 500 ) ), array( 'id' => $id ) );
		} else {
			if ( (int) Db::value( 'SELECT COUNT(*) FROM {links} WHERE story_id = %d', $where['story_id'] ) >= self::MAX ) {
				throw new Error( 'invalid', "$skey has " . self::MAX . ' links already: take one off first.', 400 );
			}
			Db::insert( 'links', $where + array(
				'project_id'       => (int) $story['project_id'],
				'note'             => mb_substr( trim( $note ), 0, 500 ),
				'created_by_user'  => $actor->user_id,
				'created_by_agent' => mb_substr( $actor->agent, 0, 100 ),
				'created_at'       => Db::now(),
			) );
		}
		return array( 'key' => $skey, 'links' => self::of( (int) $story['id'] ) );
	}

	/**
	 * A link Dispatch found itself (a commit naming the story, DSP-40), added once: true when it is new, with $said on
	 * the story's timeline. $story is its row (id, project_id).
	 */
	public static function add_found( array $story, string $kind, string $target, string $note, Actor $by, string $said ): bool {
		$target = self::clean( $kind, $target );
		return (bool) Db::transaction( function () use ( $story, $kind, $target, $note, $by, $said ) {
			if ( Db::value( 'SELECT id FROM {links} WHERE story_id = %d AND kind = %s AND target = %s FOR UPDATE', $story['id'], $kind, $target ) ) {
				return false;
			}
			Db::insert( 'links', array(
				'project_id'       => (int) $story['project_id'],
				'story_id'         => (int) $story['id'],
				'kind'             => $kind,
				'target'           => $target,
				'note'             => mb_substr( $note, 0, 500 ),
				'created_by_user'  => $by->user_id,
				'created_by_agent' => $by->agent,
				'created_at'       => Db::now(),
			) );
			Entries::write( $by, (int) $story['id'], 'link', $said );
			return true;
		} );
	}

	/**
	 * Says the story waits on $other (DSP-27), or (remove) no longer. Refused: itself, and a loop (the other already
	 * waits on this one, however far round). Its timeline says so either way. Returns the story's blockers.
	 */
	private static function wait( Actor $actor, array $story, string $skey, string $other, string $note, bool $remove ): array {
		return Db::transaction( function () use ( $actor, $story, $skey, $other, $note, $remove ) {
			$them = Stories::row( $actor, $other );
			$okey = "{$them['pkey']}-{$them['number']}";
			if ( (int) $them['id'] === (int) $story['id'] ) {
				throw new Error( 'invalid', "$skey can't wait on itself.", 400 );
			}
			$id = (int) Db::value( "SELECT id FROM {links} WHERE story_id = %d AND kind = 'blocked_by' AND target_story_id = %d", $story['id'], $them['id'] );
			if ( $remove ) {
				if ( ! $id ) {
					throw new Error( 'not_found', "$skey doesn't wait on $okey.", 404 );
				}
				Db::delete( 'links', array( 'id' => $id ) );
				Entries::write( $actor, (int) $story['id'], 'link', "No longer waits on $okey." . ( '' !== $note ? " $note" : '' ) );
				Blocked::release( $actor, (int) $story['id'], "It no longer waits on $okey" );
			} elseif ( ! $id ) {
				$path = self::path( (int) $them['id'], (int) $story['id'] );
				if ( $path ) {
					throw new Error( 'loop', "$okey already waits on $skey (" . implode( ' waits on ', array_merge( array( $okey ), $path ) ) . "), so $skey can't wait on it: that would be a loop.", 409 );
				}
				Db::insert( 'links', array(
					'project_id'       => (int) $story['project_id'],
					'story_id'         => (int) $story['id'],
					'kind'             => 'blocked_by',
					'target'           => $okey,
					'target_story_id'  => (int) $them['id'],
					'note'             => mb_substr( $note, 0, 500 ),
					'created_by_user'  => $actor->user_id,
					'created_by_agent' => mb_substr( $actor->agent, 0, 100 ),
					'created_at'       => Db::now(),
				) );
				$open = ! in_array( $them['status'], self::FINISHED, true );
				Entries::write( $actor, (int) $story['id'], 'link', "Waits on $okey ({$them['title']})" . ( $open ? ': it can\'t be started until that one is finished.' : ', which is finished already.' ) . ( '' !== $note ? " $note" : '' ) );
			}
			return array( 'key' => $skey, 'blocked_by' => self::blockers( (int) $story['id'] ) );
		} );
	}

	/**
	 * The keys from $from to $to along blocked_by links (what $from waits on, and what that waits on...), or an empty
	 * array when $from doesn't come round to $to.
	 */
	private static function path( int $from, int $to ): array {
		$back = array( $from => null );
		$todo = array( $from );
		while ( $todo ) {
			$at = array_shift( $todo );
			foreach ( Db::rows( "SELECT target_story_id AS id, target FROM {links} WHERE story_id = %d AND kind = 'blocked_by'", $at ) as $l ) {
				$next = (int) $l['id'];
				if ( array_key_exists( $next, $back ) ) {
					continue;
				}
				$back[ $next ] = array( $at, $l['target'] );
				if ( $next === $to ) {
					$keys = array();
					for ( $n = $next; null !== $back[ $n ]; $n = $back[ $n ][0] ) {
						array_unshift( $keys, $back[ $n ][1] );
					}
					return $keys;
				}
				$todo[] = $next;
			}
		}
		return array();
	}

	/** The stories this one waits on (DSP-27): key, title, status, and whether it is still open. */
	public static function blockers( int $story_id ): array {
		$rows = Db::rows( "SELECT l.target, b.title, b.status FROM {links} l JOIN {stories} b ON b.id = l.target_story_id WHERE l.story_id = %d AND l.kind = 'blocked_by' ORDER BY l.id", $story_id );
		return array_map( fn( $r ) => array( 'key' => $r['target'], 'title' => $r['title'], 'status' => $r['status'], 'open' => ! in_array( $r['status'], self::FINISHED, true ) ), $rows );
	}

	/** The keys of the stories that wait on this one, open or not. */
	public static function waiting( int $story_id ): array {
		return array_map( fn( $r ) => "{$r['pkey']}-{$r['number']}", Db::rows( "SELECT p.pkey, s.number FROM {links} l JOIN {stories} s ON s.id = l.story_id JOIN {projects} p ON p.id = s.project_id WHERE l.target_story_id = %d AND l.kind = 'blocked_by' ORDER BY s.number", $story_id ) );
	}

	/**
	 * For a list of stories: each one's open blockers' keys, by story id, in one query (the board, the briefing), then
	 * the open downloads it waits on, as "download Q12" (DSP-159).
	 */
	public static function open_blockers( array $story_ids ): array {
		if ( ! $story_ids ) {
			return array();
		}
		$ids = implode( ',', array_map( 'intval', $story_ids ) );
		$out = array();
		foreach ( Db::rows( "SELECT l.story_id, l.target FROM {links} l JOIN {stories} b ON b.id = l.target_story_id WHERE l.story_id IN ($ids) AND l.kind = 'blocked_by' AND b.status NOT IN ('done','wontdo') ORDER BY l.id" ) as $r ) {
			$out[ (int) $r['story_id'] ][] = $r['target'];
		}
		foreach ( Questions::open_downloads( $story_ids ) as $id => $downloads ) {
			$out[ $id ] = array_merge( $out[ $id ] ?? array(), $downloads );
		}
		return $out;
	}

	/**
	 * $story_id was just finished: each story that waited on it gets a note on its timeline, saying it is free to start
	 * or what it still waits on (DSP-27). Call inside the caller's transaction.
	 */
	public static function finished( Actor $actor, int $story_id, string $key ): void {
		foreach ( Db::rows( "SELECT story_id FROM {links} WHERE target_story_id = %d AND kind = 'blocked_by'", $story_id ) as $r ) {
			$still = self::open_blockers( array( (int) $r['story_id'] ) )[ (int) $r['story_id'] ] ?? array();
			Entries::write( $actor, (int) $r['story_id'], 'link', "$key is finished: " . ( $still ? 'this still waits on ' . implode( ', ', $still ) . '.' : 'nothing blocks this now, so it can be started.' ) );
			Blocked::release( $actor, (int) $r['story_id'], "$key is finished" ); // DSP-189
		}
	}

	/** A story's links, oldest first, each with the page it opens when there is one. */
	public static function of( int $story_id ): array {
		$rows = Db::rows( "SELECT * FROM {links} WHERE story_id = %d AND kind <> 'blocked_by' ORDER BY id", $story_id );
		if ( ! $rows ) {
			return array();
		}
		$repo = self::default_repo( (int) $rows[0]['project_id'] );
		return array_map( fn( $r ) => array(
			'kind'   => $r['kind'],
			'target' => $r['target'],
			'url'    => self::url( $r['kind'], $r['target'], $repo ),
			'note'   => $r['note'],
			'by'     => $r['created_by_agent'],
			'at'     => Projects::iso( $r['created_at'] ),
		), $rows );
	}

	/** Whether the story is linked to its change: a commit, a branch or a PR. */
	public static function has_change( int $story_id ): bool {
		return (bool) Db::value( "SELECT COUNT(*) FROM {links} WHERE story_id = %d AND kind IN ('commit','branch','pr')", $story_id );
	}

	/** A commit's hash or a branch's name, as check_in takes it: which of the two it is. */
	public static function change_kind( string $target ): string {
		$t = trim( $target );
		return preg_match( '#^(?:[\w.-]+/[\w.-]+@)?[0-9a-f]{7,40}$#i', $t ) || preg_match( '#/commit/[0-9a-f]{7,40}/?$#i', $t ) ? 'commit' : 'branch';
	}

	/**
	 * $target in one form for its kind, or refused saying what the kind takes. GitHub URLs become their short form:
	 * https://github.com/o/n/commit/abc1234 is o/n@abc1234.
	 */
	public static function clean( string $kind, string $target ): string {
		$t   = trim( $target );
		$bad = fn() => new Error( 'invalid', "A $kind link is " . self::KINDS[ $kind ] . "; \"$target\" isn't.", 400 );
		if ( '' === $t || mb_strlen( $t ) > 300 || preg_match( '/[\x00-\x1f]/', $t ) ) {
			throw $bad();
		}
		$gh    = '#^https?://(?:www\.)?github\.com/([\w.-]+/[\w.-]+)/';
		$repo  = '(?:([\w.-]+/[\w.-]+)';
		switch ( $kind ) {
			case 'commit':
				if ( preg_match( $gh . 'commit/([0-9a-f]{7,40})/?$#i', $t, $m ) ) {
					return strtolower( "$m[1]@$m[2]" );
				}
				if ( preg_match( '#^' . $repo . '@)?([0-9a-f]{7,40})$#i', $t, $m ) ) {
					return strtolower( ( '' !== $m[1] ? "$m[1]@" : '' ) . $m[2] );
				}
				throw $bad();
			case 'branch':
				if ( preg_match( $gh . 'tree/(.+?)/?$#i', $t, $m ) ) {
					return strtolower( $m[1] ) . ':' . $m[2];
				}
				if ( preg_match( '#^' . $repo . ':)?([^\s:~^?*\[\\\\]+)$#', $t, $m ) && ! str_contains( $m[2], '..' ) ) {
					return ( '' !== $m[1] ? strtolower( $m[1] ) . ':' : '' ) . $m[2];
				}
				throw $bad();
			case 'pr':
			case 'issue':
				if ( preg_match( $gh . '(?:pull|issues)/(\d+)/?$#i', $t, $m ) ) {
					return strtolower( $m[1] ) . "#$m[2]";
				}
				if ( preg_match( '#^' . $repo . ')?\#(\d+)$#', $t, $m ) ) {
					return strtolower( $m[1] ) . "#$m[2]";
				}
				throw $bad();
			case 'release':
				if ( preg_match( $gh . 'releases/tag/([^\s/]+)/?$#i', $t, $m ) ) {
					return strtolower( $m[1] ) . "@$m[2]";
				}
				if ( preg_match( '#^' . $repo . '@)?([^\s@/]+)$#', $t, $m ) ) {
					return ( '' !== $m[1] ? strtolower( $m[1] ) . '@' : '' ) . $m[2];
				}
				throw $bad();
			case 'test':
				return self::is_url( $t ) ? $t : mb_substr( $t, 0, 200 );
			case 'blocked_by':
				if ( ! preg_match( '/^[A-Za-z][A-Za-z0-9]{1,9}-\d+$/', $t ) ) {
					throw $bad();
				}
				return strtoupper( $t );
			default: // url
				if ( ! self::is_url( $t ) ) {
					throw $bad();
				}
				return $t;
		}
	}

	private static function is_url( string $t ): bool {
		// By its form only: no lookup of the host, which a page would otherwise do on every view.
		return (bool) preg_match( '#^https?://[^\s/]+\.[^\s]+$#i', $t ) && false !== filter_var( $t, FILTER_VALIDATE_URL );
	}

	/** The project's GitHub repo a short target means: its first watched repo, or none. */
	private static function default_repo( int $project_id ): string {
		$repos = (string) Db::value( 'SELECT github_repos FROM {projects} WHERE id = %d', $project_id );
		return '' === $repos ? '' : explode( "\n", $repos )[0];
	}

	/** The page a link opens, or '' when it has none (a test result in words, a short target with no repo). */
	private static function url( string $kind, string $target, string $repo ): string {
		if ( in_array( $kind, array( 'url', 'test' ), true ) ) {
			return self::is_url( $target ) ? $target : '';
		}
		$sep = array( 'commit' => '@', 'release' => '@', 'branch' => ':', 'pr' => '#', 'issue' => '#' )[ $kind ];
		$at  = strpos( $target, $sep );
		if ( false !== $at && ( '#' === $sep || str_contains( substr( $target, 0, $at ), '/' ) ) ) {
			$repo   = '#' === $sep && 0 === $at ? $repo : substr( $target, 0, $at );
			$target = substr( $target, $at + 1 );
		}
		if ( '' === $repo ) {
			return '';
		}
		$base = 'https://github.com/' . $repo;
		switch ( $kind ) {
			case 'commit':
				return "$base/commit/$target";
			case 'branch':
				return "$base/tree/" . implode( '/', array_map( 'rawurlencode', explode( '/', $target ) ) );
			case 'pr':
				return "$base/pull/$target";
			case 'issue':
				return "$base/issues/$target";
			default:
				return "$base/releases/tag/" . rawurlencode( $target );
		}
	}
}
