<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\History;
use Dispatch\Roles;
use Dispatch\Workflow;

/**
 * Projects: a short key (APP), a name, a description agents keep current, a status, whether another agent reviews
 * the work (review; off by default, so the agent that did a story closes it and it is marked self-reviewed; stored as
 * its opposite, one_agent, DSP-51 and DSP-127), and its standing epic for small fixes (DSP-71).
 *
 * Who sees a project (DSP-59): a private one only the people on its members list (its maker always is); a shared one
 * them and its maker's friends too, read only (DSP-230, decision 611; before, every Dispatch user); the owner
 * (dispatch_manage) sees everything. A person's agents use that person's key, so they see exactly what the person
 * sees. A friend's write is refused in row(), as read_only, once the call has asked to write (Actor::must). It is enforced here, in row(): every service finds its
 * project (and Stories::row a story's project) through it, and a project the actor can't see gets the same "no
 * project" refusal as a key that doesn't exist, so nothing says it is there.
 */
final class Projects {

	const STATUSES = array( 'active', 'paused', 'archived' );

	/** Who sees a shared project (DSP-230): 'friends' (the default) or 'everyone' with a Dispatch role, as before. */
	const SHARED_WITH = 'dispatch_shared_with';

	/** Whether this site shows shared projects to every Dispatch user (Settings → General), for a team that wants that. */
	public static function shared_with_everyone(): bool {
		return 'everyone' === get_option( self::SHARED_WITH, 'friends' );
	}

	/**
	 * Every story belongs to an epic (owner, 2026-12-01; DSP-71), so every project has one standing epic for bugs and
	 * small things that belong to no bigger piece of work. projects.standing_epic_id points at it; the title is how an
	 * epic made by hand before that (DSP-68) is recognized.
	 */
	const STANDING_EPIC = 'Bug fixes and small things';
	const STANDING_BODY = "The standing epic for bugs and small things that don't belong to a bigger piece of work. A bug triaged without an epic lands here, and any small fix may go here too. It stays open: it is never finished.";

	/**
	 * Creates a project. Anyone who can write may (DSP-59). A project a Dispatch user makes is private to them unless
	 * they say otherwise; the owner's is shared unless the owner says otherwise. Its maker is always on its members
	 * list, so it stays theirs if it is made private later.
	 */
	public static function create( Actor $actor, string $key, string $name, string $description = '', ?bool $private = null, bool $review = false ): array {
		$actor->must( Roles::WRITE, 'create projects' );
		$key     = self::clean_key( $key );
		$name    = self::clean_name( $name );
		$private = $private ?? ! $actor->is_owner();

		return Db::transaction( function () use ( $actor, $key, $name, $description, $private, $review ) {
			if ( Db::value( 'SELECT id FROM {projects} WHERE pkey = %s', $key ) ) {
				throw new Error( 'project_exists', "There's already a project $key. Pick another key.", 409 );
			}
			$now = Db::now();
			$id  = Db::insert( 'projects', array(
				'pkey'             => $key,
				'name'             => $name,
				'description'      => $description,
				'status'           => 'active',
				'private'          => $private ? 1 : 0,
				// Agents close their own work unless the owner turns on review by another agent. Set here, not by the
				// column's default (0, review on), so no project from before this rule changes.
				'one_agent'        => $review ? 0 : 1,
				'next_number'      => 1,
				'github_repos'     => '', // a text column has no default
				'areas'            => '',
				'test_commands'    => '',
				'created_by_user'  => $actor->user_id,
				'created_by_agent' => $actor->agent,
				'created_at'       => $now,
				'updated_at'       => $now,
			) );
			History::record( $actor, $id, 'project', $id, array(
				'created'     => array( null, $key ),
				'name'        => array( null, $name ),
				'description' => array( null, '' === $description ? null : $description ),
				'private'     => array( null, $private ? 1 : 0 ),
			) );
			if ( $actor->user_id ) {
				self::add_member( $actor, $id, $actor->user_id );
			}
			self::standing_epic( $actor, $id );
			CoreMemory::ensure_first( $id ); // item 1 of its Dispatch core memory (DSP-167)
			CorePresets::for_new_project( $actor, $id, $actor->user_id ); // then its maker's presets for new projects (DSP-169)
			return self::shape( self::row_by_id( $id ) );
		} );
	}

	public static function get( Actor $actor, string $key ): array {
		$actor->must( Roles::READ, 'see projects' );
		return self::shape( self::row( $actor, $key ) );
	}

	/** Every project the actor can see, with how many stories it has in each status (every status, in board order). */
	/**
	 * The projects in this actor's lists: their own (made by them, or with them on the list) and the shared ones. The
	 * owner sees every project, but other people's private ones only with $all (DSP-116), never mixed in by default.
	 */
	public static function list( Actor $actor, bool $all = false ): array {
		$actor->must( Roles::READ, 'see projects' );
		$counts = array();
		foreach ( Db::rows( "SELECT project_id, status, COUNT(*) AS n FROM {stories} WHERE type <> 'epic' GROUP BY project_id, status" ) as $c ) { // stories only, as the briefing counts
			$counts[ (int) $c['project_id'] ][ $c['status'] ] = (int) $c['n'];
		}
		return array_map(
			fn( $row ) => self::shape( $row ) + array( 'counts' => array_merge( Workflow::zero_counts(), $counts[ (int) $row['id'] ] ?? array() ) ) + self::friend_mark( $actor, $row ),
			$all ? self::visible_rows( $actor ) : array_values( array_filter( self::visible_rows( $actor ), fn( $r ) => self::is_mine( $actor, $r ) ) )
		);
	}

	/** A friend's shared project says whose it is and that it is read only (DSP-230); the actor's own say nothing. */
	public static function friend_mark( Actor $actor, array $row ): array {
		$whose = self::friend_only( $actor, $row );
		return null === $whose ? array() : array( 'friend' => $whose, 'read_only' => true );
	}

	/** Other people's private projects the owner can open but that aren't in their lists (DSP-116): none for anyone else. */
	public static function others( Actor $actor ): array {
		$mine = array_column( self::list( $actor ), 'key' );
		return array_values( array_filter( self::list( $actor, true ), fn( $p ) => ! in_array( $p['key'], $mine, true ) ) );
	}

	/** Whether a project is in the actor's own list: shared (seen as theirs, or a friend's), or with them on its list. */
	private static function is_mine( Actor $actor, array $row ): bool {
		return ! (int) $row['private'] || self::on_it( $actor, $row );
	}

	/** The projects this actor can see, by key: all for the owner; otherwise theirs, those they are on and their friends' shared ones. */
	public static function visible_rows( Actor $actor ): array {
		if ( $actor->is_owner() ) {
			return Db::rows( 'SELECT * FROM {projects} ORDER BY pkey' );
		}
		if ( self::shared_with_everyone() ) {
			return Db::rows( 'SELECT p.* FROM {projects} p WHERE p.private = 0 OR p.created_by_user = %d OR EXISTS (SELECT 1 FROM {project_members} m WHERE m.project_id = p.id AND m.user_id = %d) ORDER BY p.pkey', $actor->user_id, $actor->user_id );
		}
		$friends = Friends::ids( $actor->user_id );
		$in      = $friends ? ' OR ( p.private = 0 AND p.created_by_user IN (' . implode( ',', array_fill( 0, count( $friends ), '%d' ) ) . ') )' : '';
		return Db::rows( 'SELECT p.* FROM {projects} p WHERE p.created_by_user = %d OR EXISTS (SELECT 1 FROM {project_members} m WHERE m.project_id = p.id AND m.user_id = %d)' . $in . ' ORDER BY p.pkey', $actor->user_id, $actor->user_id, ...$friends );
	}

	/** Whether the actor sees this project: theirs, one they are on, a friend's shared one, or any, for the owner. */
	public static function can_see( Actor $actor, array $row ): bool {
		if ( $actor->is_owner() || ( ! (int) $row['private'] && self::shared_with_everyone() ) || self::on_it( $actor, $row ) ) {
			return true;
		}
		return ! (int) $row['private'] && Friends::are( $actor->user_id, (int) ( $row['created_by_user'] ?? 0 ) );
	}

	/** Whether the actor made the project or is on its list. */
	private static function on_it( Actor $actor, array $row ): bool {
		return (int) ( $row['created_by_user'] ?? 0 ) === $actor->user_id
			|| null !== Db::value( 'SELECT user_id FROM {project_members} WHERE project_id = %d AND user_id = %d', $row['id'], $actor->user_id );
	}

	/**
	 * The name of the friend whose shared project this is, when the actor sees it only as their friend (DSP-230): read
	 * only. Null when it is the actor's own, they are on it, or they are the owner.
	 */
	public static function friend_only( Actor $actor, array $row ): ?string {
		if ( $actor->is_owner() || self::shared_with_everyone() || self::on_it( $actor, $row ) || ! self::can_see( $actor, $row ) ) {
			return null;
		}
		return Stories::user_name( (int) $row['created_by_user'] );
	}

	/**
	 * Adds a person to a project's members list, or takes them off it ($stop), and returns the project. The project's
	 * maker and the owner do it. The person is named by user name, email or display name, and must have a Dispatch
	 * role. The maker stays on it: they made it. On a shared project the list is kept, and counts once it is private.
	 */
	public static function share( Actor $actor, string $key, string $person, bool $stop = false ): array {
		$actor->must( Roles::WRITE, 'share projects' );
		return Db::transaction( function () use ( $actor, $key, $person, $stop ) {
			$row = self::row( $actor, $key, true );
			self::must_manage( $actor, $row, $stop ? 'take people off it' : 'share it' );
			$user = self::person( $person );
			$on   = null !== Db::value( 'SELECT user_id FROM {project_members} WHERE project_id = %d AND user_id = %d', $row['id'], $user->ID );
			if ( $stop && $on ) {
				if ( (int) $row['created_by_user'] === $user->ID ) {
					throw new Error( 'invalid', "{$user->display_name} made {$row['pkey']}, so they stay on it.", 400 );
				}
				Db::delete( 'project_members', array( 'project_id' => $row['id'], 'user_id' => $user->ID ) );
				History::record( $actor, (int) $row['id'], 'project', (int) $row['id'], array( 'member' => array( $user->user_login, null ) ) );
			} elseif ( ! $stop && ! $on ) {
				self::add_member( $actor, (int) $row['id'], $user->ID );
			}
			return self::shape( self::row_by_id( (int) $row['id'] ) );
		} );
	}

	private static function add_member( Actor $actor, int $project_id, int $user_id ): void {
		Db::insert( 'project_members', array( 'project_id' => $project_id, 'user_id' => $user_id, 'added_by_user' => $actor->user_id, 'added_at' => Db::now() ) );
		$user = get_userdata( $user_id );
		History::record( $actor, $project_id, 'project', $project_id, array( 'member' => array( null, $user ? $user->user_login : (string) $user_id ) ) );
	}

	/** The user meta that remembers a person's starting project, so it is made once (DSP-59). */
	const STARTING_META = 'dispatch_starting_project';

	/**
	 * A person's own private space, made when they become a Dispatch user (DSP-59): a project named "<their name>'s
	 * projects", keyed from their name (2 to 4 letters, made unique), with its standing epic and a short vision saying
	 * it is theirs. Made once per person, whatever happens to their role later. Returns the key, or null when nothing
	 * was made. The filter dispatch_starting_projects turns it off (the test suite does, except where it is tested).
	 */
	public static function starting_project( int $user_id ): ?string {
		$user = get_userdata( $user_id );
		if ( ! $user || ! in_array( Roles::MEMBER, (array) $user->roles, true ) || ! apply_filters( 'dispatch_starting_projects', true ) ) {
			return null;
		}
		if ( get_user_meta( $user_id, self::STARTING_META, true ) ) {
			return null;
		}
		$name  = trim( (string) $user->display_name ) ?: $user->user_login;
		$actor = new Actor( $user_id, 'Dispatch' );
		$key   = self::free_key( $name, $user->user_login );
		Db::transaction( function () use ( $actor, $key, $name, $user_id ) {
			self::create( $actor, $key, "$name's projects", "$name's own space in Dispatch.", true );
			Docs::update( $actor, $key, 'vision', "# $name's projects\n\nThis is $name's own space in Dispatch, made with their account. It is private: only $name (and the site's owner) can see it, and $name's agents see what $name sees.\n\nAdd stories here, or make more projects. To work on something with another person, share a project with them (update_project with share), and they see it too.", 'Made with the account.' );
			update_user_meta( $user_id, self::STARTING_META, $key );
		} );
		return $key;
	}

	/** starting_project() for the user and role hooks: a failure is logged, never stops the account being made. */
	public static function on_new_user( $user_id ): void {
		try {
			self::starting_project( (int) $user_id );
		} catch ( \Throwable $e ) {
			// The site's own error log is the only place this can go: the account is being made, nobody is shown a page.
			error_log( 'Dispatch could not make a starting project for user ' . (int) $user_id . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/** A free project key from the first name that has 2 letters or more: its first 4 letters, or close to them. */
	private static function free_key( string ...$names ): string {
		$letters = '';
		foreach ( $names as $n ) {
			$letters = strtoupper( (string) preg_replace( '/[^A-Za-z]/', '', remove_accents( $n ) ) );
			if ( strlen( $letters ) >= 2 ) {
				break;
			}
		}
		if ( strlen( $letters ) < 2 ) {
			$letters = 'MY';
		}
		$free = fn( string $k ) => null === Db::value( 'SELECT id FROM {projects} WHERE pkey = %s', $k );
		if ( $free( substr( $letters, 0, 4 ) ) ) {
			return substr( $letters, 0, 4 );
		}
		// Keep as many of the first letters as can be kept, and change the end: SARA, then SARB ... SAAA ...
		for ( $keep = min( 3, strlen( $letters ) ); $keep >= 1; $keep-- ) {
			foreach ( self::tails( 4 - $keep ) as $tail ) {
				if ( $free( substr( $letters, 0, $keep ) . $tail ) ) {
					return substr( $letters, 0, $keep ) . $tail;
				}
			}
		}
		throw new Error( 'project_exists', 'Every project key made from that name is taken.', 409 );
	}

	/** Every string of $n letters, A to Z, in order. */
	private static function tails( int $n ): \Generator {
		if ( 0 === $n ) {
			yield '';
			return;
		}
		foreach ( self::tails( $n - 1 ) as $head ) {
			foreach ( range( 'A', 'Z' ) as $c ) {
				yield $head . $c;
			}
		}
	}

	/**
	 * Whether $actor owns the project, for the owner-or-lead actions (changing a story's type, assigning and freeing it, closing it untimed): the
	 * site's owner, or the person who made the project (DSP-115). Their agents, the lead among them, act on their key.
	 */
	public static function owns( Actor $actor, int $project_id ): bool {
		return $actor->is_owner() || (int) Db::value( 'SELECT created_by_user FROM {projects} WHERE id = %d', $project_id ) === $actor->user_id;
	}

	/** owns(), by the project's key. */
	public static function owns_key( Actor $actor, string $key ): bool {
		return self::owns( $actor, (int) self::row( $actor, $key )['id'] );
	}

	/** The project's maker and the owner manage who sees it; anyone else is refused in plain words. */
	private static function must_manage( Actor $actor, array $row, string $to_do ): void {
		if ( ! $actor->is_owner() && (int) $row['created_by_user'] !== $actor->user_id ) {
			throw new Error( 'forbidden', "Only the person who made {$row['pkey']} (or the owner) can $to_do.", 403 );
		}
	}

	/**
	 * Who sees a project, for its board's "Who can see this" panel (DSP-85): private or shared, the people on its list
	 * with their user names (its maker and the owner marked), and whether this person may change it (its maker or the owner, the
	 * same rule share and update apply).
	 */
	public static function sharing( Actor $actor, string $key ): array {
		$actor->must( Roles::READ, 'see projects' );
		$row    = self::row( $actor, $key );
		$people = array();
		foreach ( Db::rows( 'SELECT user_id FROM {project_members} WHERE project_id = %d ORDER BY added_at, user_id', $row['id'] ) as $m ) {
			$user     = get_userdata( (int) $m['user_id'] );
			$people[] = array(
				'login' => $user ? $user->user_login : (string) $m['user_id'],
				'name'  => Stories::user_name( (int) $m['user_id'] ),
				'maker' => (int) $m['user_id'] === (int) $row['created_by_user'],
				'owner' => $user && user_can( $user, Roles::MANAGE ),
			);
		}
		return array(
			'private'    => (bool) $row['private'],
			'people'     => $people,
			'can_change' => $actor->is_owner() || (int) $row['created_by_user'] === $actor->user_id,
		);
	}

	/** A person with a Dispatch role, by user name, email or display name. */
	private static function person( string $who ): \WP_User {
		$who  = trim( $who );
		$user = get_user_by( 'login', $who ) ?: get_user_by( 'email', $who );
		if ( ! $user && '' !== $who ) {
			$found = get_users( array( 'search' => $who, 'search_columns' => array( 'display_name' ), 'number' => 2 ) );
			$user  = 1 === count( $found ) ? $found[0] : null;
		}
		if ( ! $user || ! user_can( $user, Roles::READ ) ) {
			throw new Error( 'not_found', "There's no Dispatch user \"$who\". Name them by their user name or email.", 404 );
		}
		return $user;
	}

	/**
	 * Changes a project's name, description, status, review (or one_agent, its opposite) or private. Anyone who can write may keep the
	 * description current; the name and status are the owner's (and the lead's, with the owner's key) or, for their
	 * own project, its maker's; review is the owner's; private (who sees it, DSP-59) its maker's and the owner's.
	 */
	public static function update( Actor $actor, string $key, array $fields ): array {
		$actor->must( Roles::WRITE, 'change projects' );
		$unknown = array_diff( array_keys( $fields ), array( 'name', 'description', 'status', 'review', 'one_agent', 'private', 'repo', 'transcripts', 'github_repos', 'areas', 'lead', 'test_commands', 'size_unit', 'size_how', 'size_total' ) );
		if ( $unknown ) {
			throw new Error( 'invalid', 'A project has no field ' . implode( ', ', $unknown ) . '. You can change name, description, status, review, private, repo, github_repos, areas, lead, test_commands, size_unit, size_how and size_total.' );
		}
		if ( array_intersect_key( $fields, array_flip( array( 'size_unit', 'size_how', 'size_total' ) ) ) ) {
			$fields = Measure::clean_fields( $actor, $fields ); // DSP-131
		}
		if ( isset( $fields['lead'] ) ) {
			// The lead agent's name (DSP-115), as its sessions go by it; '' for none.
			$fields['lead'] = '' === trim( (string) $fields['lead'] ) ? '' : Actor::clean_name( (string) $fields['lead'] );
		}
		if ( isset( $fields['areas'] ) ) {
			$actor->must( Roles::MANAGE, "set a project's areas" );
			$fields['areas'] = implode( "\n", self::still_used( self::row( $actor, $key ), self::clean_areas( $fields['areas'] ) ) );
		}
		if ( isset( $fields['github_repos'] ) ) {
			$actor->must( Roles::MANAGE, 'say which GitHub repos a project watches' );
			$fields['github_repos'] = implode( "\n", self::clean_github_repos( $fields['github_repos'] ) );
		}
		if ( isset( $fields['test_commands'] ) ) {
			$fields['test_commands'] = TestRuns::clean_commands( $fields['test_commands'] ); // DSP-120
		}
		if ( isset( $fields['repo'] ) ) {
			$fields['repo'] = self::clean_repo( (string) $fields['repo'] );
		}
		if ( isset( $fields['private'] ) ) {
			$fields['private'] = self::yes( $fields['private'] ) ? 1 : 0;
		}
		if ( isset( $fields['transcripts'] ) ) {
			$actor->must( Roles::MANAGE, "keep a project's session transcripts" );
			$fields['transcripts'] = self::yes( $fields['transcripts'] ) ? 1 : 0;
		}
		if ( isset( $fields['review'] ) ) { // review by another agent: the stored one_agent is its opposite
			$fields['one_agent'] = ! self::yes( $fields['review'] );
			unset( $fields['review'] );
		}
		if ( isset( $fields['one_agent'] ) ) {
			$fields['one_agent'] = self::yes( $fields['one_agent'] ) ? 1 : 0;
		}
		if ( isset( $fields['name'] ) ) {
			$fields['name'] = self::clean_name( $fields['name'] );
		}
		if ( isset( $fields['status'] ) && ! in_array( $fields['status'], self::STATUSES, true ) ) {
			throw new Error( 'invalid', "A project's status is one of " . implode( ', ', self::STATUSES ) . '.' );
		}

		return Db::transaction( function () use ( $actor, $key, $fields ) {
			$row = self::row( $actor, $key, true );
			if ( isset( $fields['name'] ) || isset( $fields['status'] ) ) {
				if ( (int) $row['created_by_user'] !== $actor->user_id ) {
					$actor->must( Roles::MANAGE, "change a project's name or status" );
				}
			}
			if ( isset( $fields['private'] ) ) {
				self::must_manage( $actor, $row, 'say who sees it' );
			}
			if ( isset( $fields['lead'] ) ) {
				self::must_manage( $actor, $row, 'name its lead' );
			}
			// Agents close their own work unless the project's owner turns on review by another agent (decision #295):
			// its maker, for that project only, or the site's owner.
			if ( isset( $fields['one_agent'] ) ) {
				self::must_manage( $actor, $row, 'turn review by another agent on or off' );
			}
			$changes = array();
			foreach ( $fields as $f => $v ) {
				if ( (string) $row[ $f ] !== (string) $v ) {
					$changes[ $f ] = array( $row[ $f ], null === $v ? null : (string) $v );
				}
			}
			if ( $changes ) {
				Db::update( 'projects', array_map( fn( $c ) => $c[1], $changes ) + array( 'updated_at' => Db::now() ), array( 'id' => $row['id'] ) );
				History::record( $actor, (int) $row['id'], 'project', (int) $row['id'], $changes );
			}
			return self::shape( self::row_by_id( (int) $row['id'] ) );
		} );
	}

	/**
	 * The id of the project's standing epic ("Bug fixes and small things"), made the first time it is needed: with the
	 * project, or once for a project made before DSP-71. An open epic with that exact title is taken as it (so DSP-68
	 * is kept, not doubled) and remembered in projects.standing_epic_id. A new one is numbered 0 (APP-0), so it never
	 * takes a number from the project's own stories, and lands in Ready with no points, like any triaged epic.
	 */
	public static function standing_epic( Actor $actor, int $project_id ): int {
		return Db::transaction( function () use ( $actor, $project_id ) {
			// The lock holds until the transaction ends, so two callers never make two.
			$project = Db::row( 'SELECT * FROM {projects} WHERE id = %d FOR UPDATE', $project_id );
			if ( ! $project ) {
				throw new Error( 'not_found', "There's no project $project_id.", 404 );
			}
			$known = (int) $project['standing_epic_id'];
			if ( $known && Db::value( "SELECT id FROM {stories} WHERE id = %d AND project_id = %d AND type = 'epic'", $known, $project_id ) ) {
				return $known;
			}
			$id = (int) Db::value(
				"SELECT id FROM {stories} WHERE project_id = %d AND type = 'epic' AND title = %s ORDER BY status IN ('done','wontdo'), number LIMIT 1",
				$project_id,
				self::STANDING_EPIC
			);
			if ( ! $id ) {
				$id = self::make_standing_epic( $actor, $project );
			}
			Db::update( 'projects', array( 'standing_epic_id' => $id ), array( 'id' => $project_id ) );
			History::record( $actor, $project_id, 'project', $project_id, array( 'standing_epic' => array( $known ?: null, $id ) ) );
			return $id;
		} );
	}

	/** Gives every project its standing epic, once (the version 9 upgrade). Safe to run again: it changes nothing. */
	public static function add_standing_epics(): void {
		$actor = new Actor( 0, 'Dispatch' );
		foreach ( Db::rows( 'SELECT id FROM {projects} ORDER BY id' ) as $p ) {
			self::standing_epic( $actor, (int) $p['id'] );
		}
	}

	private static function make_standing_epic( Actor $actor, array $project ): int {
		$taken  = null !== Db::value( 'SELECT id FROM {stories} WHERE project_id = %d AND number = 0', $project['id'] );
		$number = 0;
		if ( $taken ) {
			$number = max( (int) $project['next_number'], 1 + (int) Db::value( 'SELECT MAX(number) FROM {stories} WHERE project_id = %d', $project['id'] ) );
			Db::update( 'projects', array( 'next_number' => $number + 1 ), array( 'id' => $project['id'] ) );
		}
		$now = Db::now();
		$id  = Db::insert( 'stories', array(
			'project_id'       => $project['id'],
			'number'           => $number,
			'type'             => 'epic',
			'title'            => self::STANDING_EPIC,
			'body'             => self::STANDING_BODY,
			'status'           => 'ready',
			'estimate_reason'  => 'Sized by its pieces.',
			'sort_order'       => Queue::end_of( (int) $project['id'] ),
			'created_by_user'  => $actor->user_id,
			'created_by_agent' => $actor->agent,
			'created_at'       => $now,
			'updated_at'       => $now,
		) );
		History::record( $actor, (int) $project['id'], 'story', $id, array(
			'created' => array( null, $project['pkey'] . '-' . $number ),
			'title'   => array( null, self::STANDING_EPIC ),
			'type'    => array( null, 'epic' ),
			'status'  => array( null, 'ready' ),
		) );
		Entries::write( $actor, $id, 'status', 'Made with the project: the standing epic for bugs and small things. Every story belongs to an epic.' );
		return $id;
	}

	/**
	 * The project's row, when the actor can see it; with $lock, held until the transaction ends. A project that isn't
	 * there and one the actor can't see get the same plain not-found, which lists only the keys they can see (DSP-59).
	 */
	public static function row( Actor $actor, string $key, bool $lock = false ): array {
		$key = strtoupper( trim( $key ) );
		$row = Db::row( 'SELECT * FROM {projects} WHERE pkey = %s' . ( $lock ? ' FOR UPDATE' : '' ), $key );
		if ( ! $row || ! self::can_see( $actor, $row ) ) {
			$keys = array_column( self::visible_rows( $actor ), 'pkey' );
			$have = $keys ? 'Projects: ' . implode( ', ', $keys ) . '.' : 'There are no projects yet.';
			throw new Error( 'not_found', "There's no project $key. $have", 404 );
		}
		if ( $actor->writing && null !== ( $whose = self::friend_only( $actor, $row ) ) ) {
			throw new Error( 'read_only', "$key is $whose's, shared with you as a friend: you can read it, not change it.", 403 );
		}
		return $row;
	}

	private static function row_by_id( int $id ): array {
		return Db::row( 'SELECT * FROM {projects} WHERE id = %d', $id );
	}

	public static function shape( array $row ): array {
		return array(
			'key'         => $row['pkey'],
			'name'        => $row['name'],
			'description' => $row['description'],
			'status'      => $row['status'],
			// Whether another agent reviews a story before it is Done. Off (the default), the agent that did it closes it,
			// moving it from Review to Done with a note; it is marked self-reviewed. one_agent is the same, reversed.
			'review'      => ! $row['one_agent'],
			'one_agent'   => (bool) $row['one_agent'],
			// The agent that leads it (DSP-115): triages, assigns and reviews on its owner's key; '' when none is named.
			'lead'        => (string) ( $row['lead'] ?? '' ),
			// Who owns it: the person who made it. They (and the site's owner) do its owner-or-lead actions.
			'owner'       => Stories::user_name( (int) $row['created_by_user'] ),
			// Private: only its members (and the owner) see it; shared: its maker's friends too, read only (DSP-230).
			'private'     => (bool) $row['private'],
			'members'     => self::members( (int) $row['id'] ),
			// The standing epic for bugs and small things (DSP-71): where a bug triaged without an epic goes.
			'standing_epic' => self::standing_epic_key( $row ),
			// The git remote whose sessions get this project's briefing at session start (DSP-105), or ''.
			'repo'        => (string) ( $row['repo'] ?? '' ),
			// The owner keeps its session transcripts (DSP-107): the hook sends them only when this is on.
			'transcripts' => (bool) ( $row['transcripts'] ?? false ),
			// The GitHub repos it watches (DSP-37), as owner/name: where its bug reports and commits come from.
			'github_repos' => '' === (string) ( $row['github_repos'] ?? '' ) ? array() : explode( "\n", $row['github_repos'] ),
			// The parts it is made of (DSP-26), like web, api, docs: each story is in one or more.
			'areas'       => self::areas( $row ),
			// The commands its test runs are known by (DSP-120): the hook times each Bash call that runs one.
			'test_commands' => TestRuns::commands( $row ),
			// Its measured size (DSP-131): the unit stories are sized in beside points, how to count it and the known
			// total; null when it sets no unit.
			'measured_size' => Measure::settings( $row ),
			'created_at'  => self::iso( $row['created_at'] ),
			'updated_at'  => self::iso( $row['updated_at'] ),
		);
	}

	/**
	 * A git remote in one form, its path without the host, however it was written (DSP-105):
	 * "git@github.com:Owner/Repo.git", "https://user@github.com/owner/repo", "ssh://git@github.com:22/owner/repo/" and
	 * "owner/repo" are all "owner/repo". The host is dropped because SSH host aliases differ by machine: the same repo
	 * is "git@github-myalias:o/r.git" on one and "git@github.com:o/r.git" on another.
	 */
	public static function clean_repo( string $remote ): string {
		$r = strtolower( trim( $remote ) );
		$r = preg_replace( '#^[a-z+]+://#', '', $r );        // https://, ssh://, git+ssh://
		$r = preg_replace( '#^[^@/]+@#', '', $r );           // user@
		$r = preg_replace( '#^([^/:]+):(?!\d+/)#', '$1/', $r ); // host:owner/repo (scp form), not host:port/
		$r = preg_replace( '#^([^/:]+):\d+/#', '$1/', $r );   // a port
		$r = preg_replace( '#(\.git)?/*$#', '', $r );
		$parts = explode( '/', $r );
		if ( count( $parts ) > 2 ) {
			array_shift( $parts ); // the host
		}
		return substr( implode( '/', $parts ), 0, 255 );
	}

	/** The most GitHub repos one project watches (DSP-37). */
	const MAX_GITHUB_REPOS = 20;

	/** A project's areas (DSP-26): how many, and how long each name. */
	const MAX_AREAS   = 30;
	const AREA_LENGTH = 40;

	/**
	 * The GitHub repos a project watches (DSP-37), each as owner/name however it was written (a list, or one string
	 * split on commas, spaces or new lines; a URL or remote works too), each once. Refused: one that isn't owner/name
	 * on GitHub, and more than MAX_GITHUB_REPOS. An empty list watches none.
	 */
	public static function clean_github_repos( $repos ): array {
		$list = is_array( $repos ) ? $repos : preg_split( '/[\s,]+/', (string) $repos );
		$out  = array();
		foreach ( $list as $r ) {
			$given = trim( (string) $r );
			if ( '' === $given ) {
				continue;
			}
			if ( preg_match( '#^(?:[a-z+]+://)?(?:[^@/]+@)?([^/:]+)[:/]#i', $given, $m ) && str_contains( $m[1], '.' ) && 'github.com' !== strtolower( $m[1] ) ) {
				throw new Error( 'invalid', "$given isn't on GitHub.", 400 );
			}
			$clean = self::clean_repo( $given );
			if ( ! preg_match( '#^[a-z0-9-]{1,39}/[a-z0-9._-]{1,100}$#', $clean ) ) {
				throw new Error( 'invalid', "A GitHub repo is written owner/name, like octocat/hello-world; \"$given\" isn't.", 400 );
			}
			$out[ $clean ] = true;
		}
		if ( count( $out ) > self::MAX_GITHUB_REPOS ) {
			throw new Error( 'invalid', 'A project watches at most ' . self::MAX_GITHUB_REPOS . ' GitHub repos.', 400 );
		}
		return array_keys( $out );
	}

	/** A project row's areas (DSP-26), in the order they were given. */
	public static function areas( array $row ): array {
		return '' === (string) ( $row['areas'] ?? '' ) ? array() : explode( "\n", $row['areas'] );
	}

	/**
	 * A project's areas (DSP-26), each once (ignoring case), from a list or one string split on commas or new lines.
	 * An area is a short name: at most AREA_LENGTH characters, at most MAX_AREAS of them. An empty list clears them.
	 */
	public static function clean_areas( $areas ): array {
		$list = is_array( $areas ) ? $areas : preg_split( '/[,\n]+/', (string) $areas );
		$out  = array();
		foreach ( $list as $a ) {
			$a = trim( preg_replace( '/\s+/u', ' ', preg_replace( '/[\x00-\x1F\x7F,]/u', '', (string) $a ) ) );
			if ( '' === $a ) {
				continue;
			}
			if ( mb_strlen( $a ) > self::AREA_LENGTH ) {
				throw new Error( 'invalid', 'An area is a short name, at most ' . self::AREA_LENGTH . " characters: \"$a\" is longer.", 400 );
			}
			$out[ mb_strtolower( $a ) ] ??= $a;
		}
		if ( count( $out ) > self::MAX_AREAS ) {
			throw new Error( 'invalid', 'A project has at most ' . self::MAX_AREAS . ' areas.', 400 );
		}
		return array_values( $out );
	}

	/** Refuses taking away an area an open story is still in: move those stories out of it first. */
	private static function still_used( array $project, array $areas ): array {
		$kept = array_map( 'mb_strtolower', $areas );
		foreach ( self::areas( $project ) as $old ) {
			if ( in_array( mb_strtolower( $old ), $kept, true ) ) {
				continue;
			}
			$keys = array_map( fn( $n ) => "{$project['pkey']}-$n", array_column( Db::rows( "SELECT number FROM {stories} WHERE project_id = %d AND FIND_IN_SET(%s, areas) AND status NOT IN ('done','wontdo') ORDER BY number LIMIT 6", $project['id'], $old ), 'number' ) );
			if ( $keys ) {
				throw new Error( 'invalid', "Open stories are still in the area $old (" . implode( ', ', $keys ) . '): give them other areas first, or keep it.', 409 );
			}
		}
		return $areas;
	}

	/**
	 * $given areas in the project's own spelling (DSP-26). Refused: one the project doesn't list, naming those it has.
	 */
	public static function known_areas( array $project, $given ): array {
		$have = array();
		foreach ( self::areas( $project ) as $a ) {
			$have[ mb_strtolower( $a ) ] = $a;
		}
		$out = array();
		foreach ( is_array( $given ) ? $given : preg_split( '/[,\n]+/', (string) $given ) as $a ) {
			$a = trim( preg_replace( '/\s+/u', ' ', (string) $a ) );
			if ( '' === $a ) {
				continue;
			}
			if ( ! isset( $have[ mb_strtolower( $a ) ] ) ) {
				throw new Error( 'invalid', "{$project['pkey']} has no area \"$a\". " . ( $have ? 'Its areas: ' . implode( ', ', $have ) . '.' : 'It has no areas yet.' ) . ' The owner or lead adds one with update_project (areas).', 400 );
			}
			$out[ $have[ mb_strtolower( $a ) ] ] = true;
		}
		return array_keys( $out );
	}

	/** The key of the project that names this git remote as its repo, among those the actor sees; null when none does. */
	public static function by_repo( Actor $actor, string $remote ): ?string {
		$repo = self::clean_repo( $remote );
		if ( '' === $repo ) {
			return null;
		}
		foreach ( Db::rows( "SELECT pkey FROM {projects} WHERE repo = %s AND status <> 'archived' ORDER BY id", $repo ) as $r ) {
			try {
				return self::row( $actor, $r['pkey'] )['pkey'];
			} catch ( Error $e ) {
				continue; // a private project this person isn't on
			}
		}
		return null;
	}

	/** The display names of the people on a project's members list, its maker first. */
	public static function members( int $project_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT user_id FROM {project_members} WHERE project_id = %d ORDER BY added_at, user_id', $project_id ) as $m ) {
			$out[] = Stories::user_name( (int) $m['user_id'] );
		}
		return $out;
	}

	private static function standing_epic_key( array $row ): ?string {
		$number = empty( $row['standing_epic_id'] ) ? null : Db::value( 'SELECT number FROM {stories} WHERE id = %d', $row['standing_epic_id'] );
		return null === $number ? null : $row['pkey'] . '-' . $number;
	}

	/** true, 1, "yes", "on" or "true" as yes; anything else as no (a form or a tool may send any of them). */
	private static function yes( $v ): bool {
		return true === $v || 1 === $v || in_array( strtolower( trim( (string) $v ) ), array( '1', 'yes', 'on', 'true' ), true );
	}

	/** UTC "Y-m-d H:i:s" as ISO 8601 with a Z. */
	public static function iso( ?string $utc ): ?string {
		return $utc ? str_replace( ' ', 'T', $utc ) . 'Z' : null;
	}

	/** Two to ten letters and digits, starting with a letter, upper case: APP, PM, SITE. */
	public static function clean_key( string $key ): string {
		$key = strtoupper( trim( $key ) );
		if ( ! preg_match( '/^[A-Z][A-Z0-9]{1,9}$/', $key ) ) {
			throw new Error( 'invalid', "\"$key\" can't be a project key: use 2 to 10 letters and digits, starting with a letter (like APP).", 400 );
		}
		return $key;
	}

	private static function clean_name( string $name ): string {
		$name = trim( $name );
		if ( '' === $name || mb_strlen( $name ) > 200 ) {
			throw new Error( 'invalid', 'A project needs a name of 1 to 200 characters.', 400 );
		}
		return $name;
	}
}
