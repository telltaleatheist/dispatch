<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;

/**
 * Dispatch's own tables. Created and kept current with dbDelta: raise VERSION whenever a table changes, and the
 * next page load brings the database up to date. Times are stored in UTC.
 */
final class Schema {

	/** Raise this when any table below, or a role in Roles, changes. */
	const VERSION = 55;

	const OPTION = 'dispatch_schema_version';

	/** Short names; the real names carry the site's table prefix and "dispatch_". */
	const TABLES = array( 'projects', 'stories', 'entries', 'history', 'docs', 'doc_versions', 'known_versions', 'notes', 'questions', 'tokens', 'project_members', 'memories', 'transcripts', 'links', 'releases', 'attachments', 'oauth', 'reviews', 'test_runs', 'ideas', 'plan_readings', 'download_stories', 'core_memory', 'core_presets', 'core_preset_items', 'embeddings', 'friends', 'records', 'record_links', 'record_fields', 'record_values', 'asset_folders' );

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'dispatch_' . $name;
	}

	/** Runs on every load; cheap unless the stored version is behind. */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::OPTION, 0 ) < self::VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		// The stored version is still the one being upgraded from here: update_option comes last.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( self::sql( $wpdb->get_charset_collate() ) );
		// Version 3: time estimates were dropped (owner, 2026-11-30); the history table keeps the old values.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN IF EXISTS time_estimate_minutes', self::table( 'stories' ) ) );
		// Version 7: sessions and tokens reported by agents were guesses (the lead, 2026-11-30); tokens are measured now.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN IF EXISTS actual_sessions, DROP COLUMN IF EXISTS actual_tokens', self::table( 'stories' ) ) );
		// Version 8: projects.one_agent and stories.self_reviewed (DSP-51) are new columns that dbDelta adds above, both
		// 0 by default, so every project already there keeps the review rule as it was.
		// Version 5: questions are their own records; stories already waiting on the owner get one each.
		Service\Questions::carry_over_flags();
		// Version 9: every story belongs to an epic (DSP-71), so every project gets its standing epic for bugs and small
		// things, once: an open epic already titled that way is kept (DSP-68), otherwise one is made.
		Service\Projects::add_standing_epics();
		// Version 11: private projects (DSP-59). projects.private is a new column, 0 by default, so every project already
		// there stays shared, seen by everyone with a Dispatch role; project_members is new and starts empty.
		// Version 12: stories.assigned_agent and assigned_at (DSP-28) are new columns, empty by default: nothing is
		// assigned until the owner or lead assigns it.
		// Version 13: tokens.dispatch and tokens.session (DSP-100) are new columns: what Dispatch's own text cost in a
		// stretch, and the session it was in. Stretches recorded before are left empty: not measured, never a guess.
		// Version 14: projects.repo (DSP-105) is new, empty by default: the git remote whose sessions get the project's
		// briefing at session start.
		// Version 15: what we know on each story (DSP-25): stories.known, known_version and known_at are new, empty by
		// default, with a full-text index on known for search; known_versions keeps every version.
		// Version 16: notes.replaced_by (DSP-106) is new, empty by default: the newer note or decision that replaces this
		// one. Nothing is replaced until someone says so.
		// Version 17: memories (DSP-87) is new and starts empty: preferences and references, indexed in MEMORY.md by
		// the hook (each a project's since version 46).
		// Version 18: projects.transcripts (DSP-107) is new and off: whether the owner keeps the project's session
		// transcripts. The transcripts table starts empty: each session's, condensed, scrubbed and gzipped, kept forever.
		// Version 19: projects.github_repos (DSP-37) is new and empty: the GitHub repos the project watches, set by the
		// owner or lead. The GitHub key (decision #280) is an option, never a column, and is kept out of autoload here.
		Service\GitHub::keep_out_of_autoload();
		// Version 20: links (DSP-38) is new and starts empty: a story's links to its commits, branches, PRs, releases,
		// issues, test results and pages. Blocked-by links (DSP-27) will share it, with target_story_id.
		// Version 21: projects.areas and stories.areas (DSP-26) are new and empty: the parts a project is made of, set by
		// the owner or lead, and the ones each story is in. Nothing has an area until someone gives it one.
		// Version 22: tokens.busy_seconds (DSP-46) is new and empty: the time the agent was busy in a stretch, from its
		// transcript. Stretches counted before it stay null: they were never measured, and nothing is guessed.
		// Version 23: releases (DSP-41) is new and starts empty: when a release shipped and notes someone wrote. A
		// release is its stories' release links, so links made before are open releases with drafted notes.
		// Version 24: stories.low_bound (DSP-42) is new and 0: a finished story's time the owner or lead marked as a low
		// bound, left out of the calibration figures. Nothing is one until someone says so.
		// Version 25: attachments (DSP-43) is new and starts empty: each screenshot or log kept on a story. The files
		// themselves live outside the web root (Attachments::dir), never in the uploads folder.
		// Version 26: oauth (DSP-84) is new and starts empty: the Claude app's sign-in codes and tokens, as hashes only.
		// Each connection is an application password, so revoking the key cuts the app off.
		// Version 27: tokens.cache_write_1h (DSP-117) is new and null: the part of cache_write written to the 1-hour
		// cache, which costs more. Stretches counted before it stay null and are priced as 5-minute writes, marked so.
		// Version 28: projects.lead (DSP-115) is new and empty: the agent its owner names as its lead.
		// Version 29: reviews (DSP-119) is new and starts empty: each review stretch an agent opened on a story. And
		// tokens.kind is 'dev' for every stretch before it; a review's tokens are 'review'.
		// Version 30: test_runs (DSP-120) is new and starts empty: each test run the hook found in a stretch's transcript.
		// projects.test_commands is empty for every project, which means the usual commands.
		// Version 31: test_runs.ended_at, source and ref (DSP-130). Runs already there are the hook's (source 'hook'),
		// and a run with no ended_at ended its seconds after ran_at.
		// Version 32: projects.size_unit, size_how and size_total, and stories.measured_size (DSP-131), empty for every
		// project and story already there: measured size is off until the owner or lead sets a unit.
		// Version 33: stories.rescoped_points and rescope_reason (DSP-133), empty for every story already there.
		// Version 34: reviews.auto (DSP-134), 0 for every review already there: each was opened with check_out.
		// Version 35: stories.hindsight_points (DSP-138), empty for every story already there.
		// Version 36: an epic follows its pieces (DSP-141); the epics already finished move to Done now.
		Service\Epics::sweep();
		// Version 48: memories.removal_asked_at and removal_asked_by (DSP-175), empty for every memory already there: an
		// agent deleting a memory's line asks the owner to remove it instead of forgetting it.
		// Version 47: reviews.listed_at (DSP-174): each closed review is listed in one answer only. Those closed before
		// count as listed, so an agent's backlog of them isn't sent once more in one answer.
		Service\Reviews::list_those_before( 47 );
		// Version 46: memories belong to a project only, shared by every agent on it (DSP-173): the project_name index is
		// new. No memories were stored in Dispatch yet, so nothing moves; user_id is who wrote each one.
		// Version 45: memories.created_by_agent, reviewed_at and struck_at (DSP-170): no memory already there is reviewed
		// or struck; who wrote each comes from its history.
		Service\Memory::fill_writers();
		// Version 44: core_presets and core_preset_items (DSP-169) are new and start empty: each owner's presets.
		// Version 43: core_memory (DSP-167) is new: every project, old and new, gets item 1, the permission rule, first.
		Service\CoreMemory::seed();
		// Version 42: questions.kind, url, what, where_wanted and note, and download_stories (DSP-159): every question
		// already there is kind question; downloads start empty.
		// Version 41: tokens.subagent (DSP-160), 0 for every stretch already there: none was marked as read from a
		// subagent's own transcript.
		// Version 40: ideas.put_off (DSP-155): the order later ones come back in, empty for every idea already there.
		// Version 39: plan_readings (DSP-157) is new and starts empty: the owner enters each reading.
		// Version 38: ideas (DSP-153) is new and starts empty: a project's bank of ideas, kept apart from its stories.
		// Version 37: stories.sized_after (DSP-152), 0 for every story already there: each was sized before it closed, or
		// never.
		// Version 49: embeddings (DSP-187) is new and starts empty: the scheduled job fills it, a story, doc, note and idea
		// at a time, when search by meaning is on.
		// Version 50: friends (DSP-230) is new and starts empty. From here a shared project is seen by its maker, its
		// members and the maker's friends, no longer by every Dispatch user (decision 611).
		// Version 51: experiments and experiment_links (DSP-233) are new and start empty.
		// Version 52: experiments get a full-text index, for search (DSP-237).
		// Version 53: asset_folders (DSP-243) is new and starts empty, and questions.folder_id is 0 for every download
		// already there: each starts Unfiled on the Assets page.
		// Version 54: records (DSP-248) replace experiments: each experiment becomes a record with its number, epic,
		// parent, notes and links, in its project's first status, and the experiments tables go. record_fields and
		// record_values start empty; projects.record_type, record_statuses and tracking are empty or 0 (a Record, the
		// default statuses, not tracking); attachments.record_id and thumb are 0 and empty (every file is a story's).
		Service\Records::carry_over_experiments();
		// Version 55: the history table gets the field_agent index (DSP-257), for what one agent checked out.
		// The roles ride on the same version: raise VERSION when they change too. Version 10: the member role is labeled
		// "Dispatch user" and is the default role for new people (DSP-78).
		Roles::install();
		update_option( self::OPTION, self::VERSION, true );
	}

	/**
	 * dbDelta is fussy: one column per line, two spaces after PRIMARY KEY, KEY rather than INDEX.
	 *
	 * @return string[] one CREATE TABLE statement per table
	 */
	public static function sql( string $collate ): array {
		$t = array();
		foreach ( self::TABLES as $name ) {
			$t[ $name ] = self::table( $name );
		}

		return array(
			"CREATE TABLE {$t['projects']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  pkey varchar(10) NOT NULL,
  name varchar(200) NOT NULL,
  description longtext NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  one_agent tinyint(1) NOT NULL DEFAULT 0,
  lead varchar(100) NOT NULL DEFAULT '',
  private tinyint(1) NOT NULL DEFAULT 0,
  standing_epic_id bigint(20) unsigned DEFAULT NULL,
  repo varchar(255) NOT NULL DEFAULT '',
  transcripts tinyint(1) NOT NULL DEFAULT 0,
  github_repos text NOT NULL,
  areas text NOT NULL,
  test_commands text NOT NULL,
  size_unit varchar(40) NOT NULL DEFAULT '',
  size_how varchar(300) NOT NULL DEFAULT '',
  size_total decimal(14,2) DEFAULT NULL,
  record_type varchar(40) NOT NULL DEFAULT '',
  record_statuses text NOT NULL,
  tracking tinyint(1) NOT NULL DEFAULT 0,
  next_number int(10) unsigned NOT NULL DEFAULT 1,
  created_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY pkey (pkey)
) $collate;",

			"CREATE TABLE {$t['stories']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  number int(10) unsigned NOT NULL,
  type varchar(20) NOT NULL DEFAULT 'story',
  title varchar(250) NOT NULL,
  body longtext NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'inbox',
  points varchar(2) DEFAULT NULL,
  confidence varchar(10) DEFAULT NULL,
  estimate_reason text DEFAULT NULL,
  priority tinyint(3) unsigned NOT NULL DEFAULT 3,
  sort_order int(10) unsigned DEFAULT NULL,
  parent_id bigint(20) unsigned DEFAULT NULL,
  needs_owner tinyint(1) NOT NULL DEFAULT 0,
  claimed_by_user bigint(20) unsigned DEFAULT NULL,
  claimed_by_agent varchar(100) DEFAULT NULL,
  claimed_at datetime DEFAULT NULL,
  last_activity_at datetime DEFAULT NULL,
  assigned_agent varchar(100) DEFAULT NULL,
  assigned_at datetime DEFAULT NULL,
  first_claimed_at datetime DEFAULT NULL,
  active_since datetime DEFAULT NULL,
  time_uncertain tinyint(1) NOT NULL DEFAULT 0,
  untimed tinyint(1) NOT NULL DEFAULT 0,
  low_bound tinyint(1) NOT NULL DEFAULT 0,
  self_reviewed tinyint(1) NOT NULL DEFAULT 0,
  areas varchar(500) NOT NULL DEFAULT '',
  active_seconds int(10) unsigned NOT NULL DEFAULT 0,
  measured_size decimal(14,2) DEFAULT NULL,
  rescoped_points varchar(2) DEFAULT NULL,
  rescope_reason text DEFAULT NULL,
  hindsight_points varchar(2) DEFAULT NULL,
  sized_after tinyint(1) NOT NULL DEFAULT 0,
  created_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  closed_at datetime DEFAULT NULL,
  known longtext DEFAULT NULL,
  known_version int(10) unsigned NOT NULL DEFAULT 0,
  known_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY project_number (project_id,number),
  KEY project_status (project_id,status),
  KEY project_order (project_id,sort_order),
  KEY claimed_by (claimed_by_user,claimed_by_agent),
  KEY parent_id (parent_id),
  FULLTEXT KEY search (title,body),
  FULLTEXT KEY known (known)
) $collate;",

			"CREATE TABLE {$t['entries']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  story_id bigint(20) unsigned NOT NULL,
  kind varchar(20) NOT NULL,
  body longtext NOT NULL,
  author_user bigint(20) unsigned NOT NULL DEFAULT 0,
  author_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY story_created (story_id,created_at)
) $collate;",

			"CREATE TABLE {$t['history']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL DEFAULT 0,
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  field varchar(50) NOT NULL,
  old_value longtext DEFAULT NULL,
  new_value longtext DEFAULT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  agent varchar(100) NOT NULL DEFAULT '',
  override tinyint(1) NOT NULL DEFAULT 0,
  note text DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY object (object_type,object_id),
  KEY field_agent (object_type,field,agent,user_id),
  KEY project_created (project_id,created_at)
) $collate;",

			"CREATE TABLE {$t['docs']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  slug varchar(100) NOT NULL,
  title varchar(250) NOT NULL,
  body longtext NOT NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  updated_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY project_slug (project_id,slug),
  FULLTEXT KEY search (title,body)
) $collate;",

			"CREATE TABLE {$t['doc_versions']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  doc_id bigint(20) unsigned NOT NULL,
  version int(10) unsigned NOT NULL,
  title varchar(250) NOT NULL,
  body longtext NOT NULL,
  note text DEFAULT NULL,
  updated_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY doc_version (doc_id,version)
) $collate;",

			"CREATE TABLE {$t['known_versions']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  story_id bigint(20) unsigned NOT NULL,
  version int(10) unsigned NOT NULL,
  body longtext NOT NULL,
  note text DEFAULT NULL,
  updated_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY story_version (story_id,version)
) $collate;",

			"CREATE TABLE {$t['notes']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  story_id bigint(20) unsigned DEFAULT NULL,
  title varchar(250) NOT NULL,
  body longtext NOT NULL,
  tags varchar(250) NOT NULL DEFAULT '',
  author_user bigint(20) unsigned NOT NULL DEFAULT 0,
  author_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  replaced_by bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY project_created (project_id,created_at),
  KEY replaced_by (replaced_by),
  KEY story_id (story_id),
  FULLTEXT KEY search (title,body,tags)
) $collate;",

			"CREATE TABLE {$t['questions']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  story_id bigint(20) unsigned NOT NULL,
  question longtext NOT NULL,
  recommendation longtext NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'open',
  asked_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  asked_by_agent varchar(100) NOT NULL DEFAULT '',
  asked_at datetime NOT NULL,
  answer longtext DEFAULT NULL,
  answered_by_user bigint(20) unsigned DEFAULT NULL,
  answered_by_agent varchar(100) DEFAULT NULL,
  answered_at datetime DEFAULT NULL,
  kind varchar(20) NOT NULL DEFAULT 'question',
  url varchar(2048) DEFAULT NULL,
  what text DEFAULT NULL,
  where_wanted text DEFAULT NULL,
  note longtext DEFAULT NULL,
  folder_id bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY project_status (project_id,status,asked_at),
  KEY project_kind (project_id,kind,status),
  KEY story_id (story_id)
) $collate;",

			// The stories a download is for (DSP-159): the same link asked for again from another story joins the open
			// one, so one download can free several stories.
			"CREATE TABLE {$t['download_stories']} (
  question_id bigint(20) unsigned NOT NULL,
  story_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (question_id,story_id),
  KEY story_id (story_id)
) $collate;",

			"CREATE TABLE {$t['tokens']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  story_id bigint(20) unsigned NOT NULL,
  history_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  agent varchar(100) NOT NULL DEFAULT '',
  input bigint(20) unsigned NOT NULL DEFAULT 0,
  output bigint(20) unsigned NOT NULL DEFAULT 0,
  cache_read bigint(20) unsigned NOT NULL DEFAULT 0,
  cache_write bigint(20) unsigned NOT NULL DEFAULT 0,
  cache_write_1h bigint(20) unsigned DEFAULT NULL,
  kind varchar(10) NOT NULL DEFAULT 'dev',
  models varchar(250) NOT NULL DEFAULT '',
  uncertain tinyint(1) NOT NULL DEFAULT 0,
  dispatch bigint(20) unsigned DEFAULT NULL,
  session varchar(64) NOT NULL DEFAULT '',
  busy_seconds int(10) unsigned DEFAULT NULL,
  subagent tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY history_id (history_id),
  KEY project_id (project_id),
  KEY story_id (story_id)
) $collate;",

			"CREATE TABLE {$t['project_members']} (
  project_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  added_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  added_at datetime NOT NULL,
  PRIMARY KEY  (project_id,user_id),
  KEY user_id (user_id)
) $collate;",

			"CREATE TABLE {$t['memories']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  project_id bigint(20) unsigned DEFAULT NULL,
  kind varchar(20) NOT NULL DEFAULT 'preference',
  file varchar(255) NOT NULL DEFAULT '',
  name varchar(100) NOT NULL,
  description varchar(250) NOT NULL DEFAULT '',
  body longtext NOT NULL,
  updated_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  forgotten_at datetime DEFAULT NULL,
  created_by_agent varchar(100) NOT NULL DEFAULT '',
  reviewed_at datetime DEFAULT NULL,
  struck_at datetime DEFAULT NULL,
  removal_asked_at datetime DEFAULT NULL,
  removal_asked_by varchar(100) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY user_kind (user_id,kind),
  KEY project_name (project_id,name)
) $collate;",

			"CREATE TABLE {$t['transcripts']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  agent varchar(100) NOT NULL DEFAULT '',
  session varchar(64) NOT NULL,
  stories varchar(255) NOT NULL DEFAULT '',
  started_at datetime DEFAULT NULL,
  ended_at datetime DEFAULT NULL,
  bytes int(10) unsigned NOT NULL DEFAULT 0,
  stored_bytes int(10) unsigned NOT NULL DEFAULT 0,
  cut tinyint(1) NOT NULL DEFAULT 0,
  body longblob NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY project_session (project_id,session),
  KEY project_ended (project_id,ended_at)
) $collate;",

			"CREATE TABLE {$t['links']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  story_id bigint(20) unsigned NOT NULL,
  kind varchar(20) NOT NULL,
  target varchar(300) NOT NULL,
  target_story_id bigint(20) unsigned DEFAULT NULL,
  note varchar(500) NOT NULL DEFAULT '',
  created_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY story_kind (story_id,kind),
  KEY target_story (target_story_id)
) $collate;",

			"CREATE TABLE {$t['releases']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  name varchar(300) NOT NULL,
  notes text DEFAULT NULL,
  shipped_at datetime DEFAULT NULL,
  shipped_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  shipped_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY project_name (project_id,name(191))
) $collate;",

			"CREATE TABLE {$t['attachments']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  story_id bigint(20) unsigned NOT NULL,
  name varchar(200) NOT NULL,
  mime varchar(50) NOT NULL,
  bytes int(10) unsigned NOT NULL,
  sha256 char(64) NOT NULL,
  stored char(32) NOT NULL,
  record_id bigint(20) unsigned NOT NULL DEFAULT 0,
  thumb char(32) NOT NULL DEFAULT '',
  created_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY story (story_id),
  KEY record (record_id)
) $collate;",

			"CREATE TABLE {$t['oauth']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(10) NOT NULL,
  hash char(64) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  app_uuid varchar(36) NOT NULL,
  client_id varchar(255) NOT NULL,
  redirect_uri varchar(255) NOT NULL,
  challenge varchar(128) NOT NULL DEFAULT '',
  resource varchar(255) NOT NULL DEFAULT '',
  expires_at datetime NOT NULL,
  used_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY hash (hash),
  KEY app_uuid (app_uuid)
) $collate;",

			"CREATE TABLE {$t['reviews']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  story_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  agent varchar(100) NOT NULL DEFAULT '',
  opened_at datetime NOT NULL,
  closed_at datetime DEFAULT NULL,
  seconds int(10) unsigned DEFAULT NULL,
  history_id bigint(20) unsigned DEFAULT NULL,
  auto tinyint(1) NOT NULL DEFAULT 0,
  listed_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY story (story_id),
  KEY reviewer (user_id,agent(50))
) $collate;",

			"CREATE TABLE {$t['test_runs']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  story_id bigint(20) unsigned NOT NULL,
  tokens_id bigint(20) unsigned NOT NULL,
  kind varchar(10) NOT NULL DEFAULT 'dev',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  agent varchar(100) NOT NULL DEFAULT '',
  command varchar(200) NOT NULL DEFAULT '',
  seconds int(10) unsigned NOT NULL DEFAULT 0,
  whole tinyint(1) NOT NULL DEFAULT 0,
  passed tinyint(1) DEFAULT NULL,
  ran_at datetime NOT NULL,
  ended_at datetime DEFAULT NULL,
  source varchar(12) NOT NULL DEFAULT 'hook',
  ref varchar(64) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY story_id (story_id),
  KEY project_id (project_id)
) $collate;",

			// A project's bank of ideas (DSP-153), sorted one at a time: new until someone says yes, later or no. Apart
			// from the stories, so they never reach the board, its counts, the queue, the briefing or the forecast.
			"CREATE TABLE {$t['ideas']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  number int(10) unsigned NOT NULL,
  title varchar(250) NOT NULL,
  body text NOT NULL,
  grp varchar(100) NOT NULL DEFAULT '',
  source varchar(250) NOT NULL DEFAULT '',
  state varchar(10) NOT NULL DEFAULT 'new',
  note text DEFAULT NULL,
  decided_by_user bigint(20) unsigned DEFAULT NULL,
  decided_by_agent varchar(100) NOT NULL DEFAULT '',
  decided_at datetime DEFAULT NULL,
  put_off bigint(20) unsigned DEFAULT NULL,
  story_id bigint(20) unsigned DEFAULT NULL,
  created_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY project_number (project_id,number),
  KEY project_state (project_id,state),
  FULLTEXT KEY search (title,body,grp,note)
) $collate;",

			// A project's Dispatch core memory (DSP-167): its few rules every agent sees, in order (position 1 first). fixed
			// marks item 1, the permission rule. preset_id is the preset an item was copied from (DSP-169), for the page.
			"CREATE TABLE {$t['core_memory']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  position int(10) unsigned NOT NULL,
  text varchar(200) NOT NULL,
  fixed tinyint(1) NOT NULL DEFAULT 0,
  preset_id bigint(20) unsigned DEFAULT NULL,
  created_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  changed_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  changed_by_agent varchar(100) NOT NULL DEFAULT '',
  changed_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY project_position (project_id,position)
) $collate;",

			// Core memory presets (DSP-169): an owner's named lists of core memory items, copied into their projects.
			// for_new_order is the preset's place among those copied into each new project, empty when it isn't one.
			"CREATE TABLE {$t['core_presets']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  owner_user bigint(20) unsigned NOT NULL,
  name varchar(100) NOT NULL,
  for_new_order int(10) unsigned DEFAULT NULL,
  created_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  changed_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  changed_by_agent varchar(100) NOT NULL DEFAULT '',
  changed_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY owner_name (owner_user,name)
) $collate;",

			// A preset's items, in order (position 1 first).
			"CREATE TABLE {$t['core_preset_items']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  preset_id bigint(20) unsigned NOT NULL,
  position int(10) unsigned NOT NULL,
  text varchar(200) NOT NULL,
  created_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  changed_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  changed_by_agent varchar(100) NOT NULL DEFAULT '',
  changed_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY preset_position (preset_id,position)
) $collate;",

			// What the subscription plan's week is worth in tokens (DSP-157): site-wide, one row a reading, kept for good.
			// detail holds each machine's tokens by model family and kind, and the prices they were weighed with.
			"CREATE TABLE {$t['plan_readings']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  plan varchar(100) NOT NULL,
  reset_at datetime NOT NULL,
  read_at datetime NOT NULL,
  percent decimal(5,2) NOT NULL,
  raw_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
  unpriced_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
  weighted_usd decimal(12,2) NOT NULL DEFAULT 0,
  detail longtext NOT NULL,
  how text NOT NULL,
  notes text NOT NULL,
  created_by_user bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY read_at (read_at)
) $collate;",

			// Search by meaning (DSP-187): each story, doc, note and idea as nomic's 768 numbers (vec, 4 bytes each) and
			// one bit per number (bits) for the fast first pass; hash is the md5 of the text embedded, so an unchanged
			// one isn't embedded again, and model lets a later model embed everything again. No vectors: refused.
			"CREATE TABLE {$t['embeddings']} (
  kind varchar(8) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  project_id bigint(20) unsigned NOT NULL,
  model varchar(64) NOT NULL,
  hash char(32) NOT NULL,
  bits varbinary(96) DEFAULT NULL,
  vec blob DEFAULT NULL,
  embedded_at datetime NOT NULL,
  PRIMARY KEY  (kind,object_id),
  KEY project_kind (project_id,kind)
) $collate;",

			// Friends (DSP-230): a request from one person to another, pending until the one asked accepts (friends,
			// both ways) or rejects it (the row goes). One row per pair, whoever asked.
			"CREATE TABLE {$t['friends']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  from_user bigint(20) unsigned NOT NULL,
  to_user bigint(20) unsigned NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'pending',
  asked_at datetime NOT NULL,
  answered_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY pair (from_user,to_user),
  KEY to_user (to_user,status)
) $collate;",

			// The folders a project's owner sorts its assets into (DSP-243): one level, named once per project. A
			// download's questions.folder_id is its folder; 0 is Unfiled.
			"CREATE TABLE {$t['asset_folders']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  name varchar(60) NOT NULL,
  created_by_user bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY project_id (project_id)
) $collate;",

			// Records (DSP-248): the things a project tracks rather than builds (a library's items, a trainer's runs),
			// numbered per project (R1), never clocked. The project names their type and sets their statuses. notes
			// holds every entry, dated and signed, appended in order; parent_id the record it sits under (0: none);
			// epic_id its epic, if any (0: none). field_text is its field values as words, for search. Experiments
			// became records in version 54.
			"CREATE TABLE {$t['records']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  number int(10) unsigned NOT NULL,
  epic_id bigint(20) unsigned NOT NULL DEFAULT 0,
  parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
  title varchar(200) NOT NULL,
  status varchar(60) NOT NULL DEFAULT '',
  notes longtext NOT NULL,
  field_text longtext NOT NULL,
  created_by_user bigint(20) unsigned NOT NULL,
  created_by_agent varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY project_number (project_id,number),
  KEY epic_id (epic_id),
  KEY parent_id (parent_id),
  FULLTEXT KEY search (title,notes,field_text)
) $collate;",

			// Two records linked, either way round: stored once, the lower id first.
			"CREATE TABLE {$t['record_links']} (
  a_id bigint(20) unsigned NOT NULL,
  b_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (a_id,b_id),
  KEY b_id (b_id)
) $collate;",

			// A project's record fields (DSP-250): a label, a type (RecordFields::TYPES), choices for a choice field (JSON,
			// in order), and their order. slug is the label in lower case with _ for spaces, once per project.
			"CREATE TABLE {$t['record_fields']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  slug varchar(60) NOT NULL,
  label varchar(80) NOT NULL,
  type varchar(12) NOT NULL,
  choices text NOT NULL,
  sort_order int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY project_slug (project_id,slug)
) $collate;",

			// A record's value for a field (DSP-250), as shown, and as a number for sorting and comparing: a number's
			// value, a choice's place in its list, yes 1 and no 0, a date as YYYYMMDD; null for text and links.
			"CREATE TABLE {$t['record_values']} (
  record_id bigint(20) unsigned NOT NULL,
  field_id bigint(20) unsigned NOT NULL,
  value text NOT NULL,
  num double DEFAULT NULL,
  PRIMARY KEY  (record_id,field_id),
  KEY field_num (field_id,num)
) $collate;",
		);
	}
}
