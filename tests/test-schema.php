<?php
use Dispatch\Schema;

/**
 * The tables exist as designed, their keys hold, and an upgrade brings an old database up to date.
 */
class Test_Schema extends WP_UnitTestCase {

	private function columns( string $table ): array {
		global $wpdb;
		return $wpdb->get_col( 'DESCRIBE ' . Schema::table( $table ), 0 );
	}

	private function index_types( string $table ): array {
		global $wpdb;
		$types = array();
		foreach ( $wpdb->get_results( 'SHOW INDEX FROM ' . Schema::table( $table ) ) as $row ) {
			$types[ $row->Key_name ] = $row->Index_type;
		}
		return $types;
	}

	public function test_every_table_exists_with_its_columns() {
		$expect = array(
			'projects'     => array( 'id', 'pkey', 'name', 'description', 'status', 'one_agent', 'private', 'standing_epic_id', 'next_number', 'created_at', 'repo', 'transcripts', 'github_repos', 'areas', 'lead', 'test_commands', 'size_unit', 'size_how', 'size_total', 'record_type', 'record_statuses', 'tracking' ),
			'stories'      => array( 'id', 'project_id', 'number', 'type', 'title', 'body', 'status', 'points', 'confidence',
				'estimate_reason', 'sort_order', 'parent_id', 'needs_owner', 'claimed_by_user',
				'claimed_by_agent', 'claimed_at', 'last_activity_at', 'assigned_agent', 'assigned_at', 'first_claimed_at', 'active_since', 'active_seconds', 'measured_size', 'areas',
				'self_reviewed', 'closed_at', 'low_bound', 'known', 'known_version', 'known_at' ),
			'entries'      => array( 'id', 'story_id', 'kind', 'body', 'author_user', 'author_agent', 'created_at' ),
			'history'      => array( 'id', 'project_id', 'object_type', 'object_id', 'field', 'old_value', 'new_value',
				'user_id', 'agent', 'override', 'note', 'created_at' ),
			'docs'         => array( 'id', 'project_id', 'slug', 'title', 'body', 'version', 'updated_by_agent' ),
			'doc_versions' => array( 'id', 'doc_id', 'version', 'title', 'body', 'note' ),
			'known_versions' => array( 'id', 'story_id', 'version', 'body', 'note', 'updated_by_agent', 'created_at' ),
			'notes'        => array( 'id', 'project_id', 'story_id', 'title', 'body', 'tags', 'author_agent', 'created_at' ),
			'questions'    => array( 'id', 'project_id', 'story_id', 'question', 'recommendation', 'status', 'asked_by_agent',
				'asked_at', 'answer', 'answered_by_agent', 'answered_at', 'kind', 'url', 'what', 'where_wanted', 'note', 'folder_id' ),
			'tokens'       => array( 'id', 'project_id', 'story_id', 'history_id', 'agent', 'input', 'output', 'cache_read',
				'cache_write', 'cache_write_1h', 'kind', 'models', 'uncertain', 'created_at', 'busy_seconds' ),
			'project_members' => array( 'project_id', 'user_id', 'added_by_user', 'added_at' ),
			'memories'     => array( 'id', 'user_id', 'project_id', 'kind', 'file', 'name', 'description', 'body', 'updated_by_agent', 'created_at', 'updated_at', 'forgotten_at' ),
			'transcripts'  => array( 'id', 'project_id', 'user_id', 'agent', 'session', 'stories', 'started_at', 'ended_at', 'bytes', 'stored_bytes', 'cut', 'body', 'created_at', 'updated_at' ),
			'links'        => array( 'id', 'project_id', 'story_id', 'kind', 'target', 'target_story_id', 'note', 'created_by_user', 'created_by_agent', 'created_at' ),
			'releases'     => array( 'id', 'project_id', 'name', 'notes', 'shipped_at', 'shipped_by_user', 'shipped_by_agent', 'created_at', 'updated_at' ),
			'attachments'  => array( 'id', 'project_id', 'story_id', 'name', 'mime', 'bytes', 'sha256', 'stored', 'record_id', 'thumb', 'created_by_user', 'created_by_agent', 'created_at' ),
			'oauth'        => array( 'id', 'kind', 'hash', 'user_id', 'app_uuid', 'client_id', 'redirect_uri', 'challenge', 'resource', 'expires_at', 'used_at', 'created_at' ),
			'reviews'      => array( 'id', 'project_id', 'story_id', 'user_id', 'agent', 'opened_at', 'closed_at', 'seconds', 'history_id' ),
			'test_runs'    => array( 'id', 'project_id', 'story_id', 'tokens_id', 'kind', 'user_id', 'agent', 'command', 'seconds', 'whole', 'passed', 'ran_at', 'ended_at', 'source', 'ref' ),
			'ideas'        => array( 'id', 'project_id', 'number', 'title', 'body', 'grp', 'source', 'state', 'note', 'decided_by_user', 'decided_by_agent', 'decided_at', 'put_off', 'story_id', 'created_by_user', 'created_by_agent', 'created_at', 'updated_at' ),
			'plan_readings' => array( 'id', 'plan', 'reset_at', 'read_at', 'percent', 'raw_tokens', 'unpriced_tokens', 'weighted_usd', 'detail', 'how', 'notes', 'created_by_user', 'created_by_agent', 'created_at' ),
			'download_stories' => array( 'question_id', 'story_id' ),
			'core_memory'  => array( 'id', 'project_id', 'position', 'text', 'fixed', 'preset_id', 'created_by_user', 'created_by_agent', 'created_at', 'changed_by_user', 'changed_by_agent', 'changed_at' ),
			'core_presets' => array( 'id', 'owner_user', 'name', 'for_new_order', 'created_by_user', 'created_by_agent', 'created_at', 'changed_by_user', 'changed_by_agent', 'changed_at' ),
			'core_preset_items' => array( 'id', 'preset_id', 'position', 'text', 'created_by_user', 'created_by_agent', 'created_at', 'changed_by_user', 'changed_by_agent', 'changed_at' ),
			'embeddings'   => array( 'kind', 'object_id', 'project_id', 'model', 'hash', 'bits', 'vec', 'embedded_at' ),
			'friends'      => array( 'id', 'from_user', 'to_user', 'status', 'asked_at', 'answered_at' ),
			'records'      => array( 'id', 'project_id', 'number', 'epic_id', 'parent_id', 'title', 'status', 'notes', 'field_text', 'created_by_user', 'created_by_agent', 'created_at', 'updated_at' ),
			'record_links' => array( 'a_id', 'b_id' ),
			'record_fields' => array( 'id', 'project_id', 'slug', 'label', 'type', 'choices', 'sort_order' ),
			'record_values' => array( 'record_id', 'field_id', 'value', 'num' ),
			'asset_folders'    => array( 'id', 'project_id', 'name', 'created_by_user', 'created_at' ),
		);
		$this->assertSame( array_keys( $expect ), Schema::TABLES );
		foreach ( $expect as $table => $cols ) {
			$have = $this->columns( $table );
			$this->assertNotEmpty( $have, "Table $table is missing." );
			foreach ( $cols as $col ) {
				$this->assertContains( $col, $have, "Table $table has no column $col." );
			}
		}
	}

	public function test_the_schema_version_is_stored() {
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::OPTION ) );
	}

	public function test_search_has_full_text_indexes() {
		foreach ( array( 'stories', 'docs', 'notes' ) as $table ) {
			$this->assertSame( 'FULLTEXT', $this->index_types( $table )['search'] ?? null, "$table has no full-text index." );
		}
		$this->assertSame( 'FULLTEXT', $this->index_types( 'stories' )['known'] ?? null, 'What we know on a story is searched too (DSP-25).' );
	}

	public function test_a_project_key_is_used_once() {
		global $wpdb;
		$row = array( 'pkey' => 'SHOP', 'name' => 'Web Shop', 'description' => '', 'created_at' => '2026-11-30 00:00:00', 'updated_at' => '2026-11-30 00:00:00' );
		$this->assertSame( 1, $wpdb->insert( Schema::table( 'projects' ), $row ) );
		$wpdb->suppress_errors( true );
		$second = $wpdb->insert( Schema::table( 'projects' ), $row );
		$wpdb->suppress_errors( false );
		$this->assertFalse( $second, 'A second project with the key SHOP was allowed.' );
	}

	public function test_a_story_number_is_used_once_per_project() {
		global $wpdb;
		$story = array( 'project_id' => 7, 'number' => 142, 'title' => 'Lancemate stands still', 'body' => '', 'created_at' => '2026-11-30 00:00:00', 'updated_at' => '2026-11-30 00:00:00' );
		$this->assertSame( 1, $wpdb->insert( Schema::table( 'stories' ), $story ) );
		$this->assertSame( 1, $wpdb->insert( Schema::table( 'stories' ), array( 'project_id' => 8 ) + $story ), 'The same number in another project must be fine.' );
		$wpdb->suppress_errors( true );
		$dupe = $wpdb->insert( Schema::table( 'stories' ), $story );
		$wpdb->suppress_errors( false );
		$this->assertFalse( $dupe, 'A second story numbered 142 in the same project was allowed.' );
	}

	public function test_an_upgrade_restores_a_missing_column() {
		global $wpdb;
		$wpdb->query( 'ALTER TABLE ' . Schema::table( 'stories' ) . ' DROP COLUMN closed_at' );
		$this->assertNotContains( 'closed_at', $this->columns( 'stories' ) );
		// Version 8 added one_agent (DSP-51): a database from before it gets the column, off for every project.
		$wpdb->insert( Schema::table( 'projects' ), array( 'pkey' => 'OLD', 'name' => 'Old', 'description' => '', 'created_at' => '2026-11-30 00:00:00', 'updated_at' => '2026-11-30 00:00:00' ) );
		$wpdb->query( 'ALTER TABLE ' . Schema::table( 'projects' ) . ' DROP COLUMN one_agent' );
		// Version 11 added private and the members list (DSP-59): a project from before it stays shared.
		$wpdb->query( 'ALTER TABLE ' . Schema::table( 'projects' ) . ' DROP COLUMN private' );
		$wpdb->query( 'DROP TABLE ' . Schema::table( 'project_members' ) );

		// Version 19 (DSP-37): a GitHub key saved with autoload on is set back to off.
		update_option( \Dispatch\Service\GitHub::OPTION, 'not-a-real-key', true );

		update_option( Schema::OPTION, Schema::VERSION - 1 );
		Schema::maybe_upgrade();

		$this->assertContains( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM $wpdb->options WHERE option_name = %s", \Dispatch\Service\GitHub::OPTION ) ), array( 'no', 'off' ), 'The GitHub key loads on every page.' );
		delete_option( \Dispatch\Service\GitHub::OPTION );
		$this->assertContains( 'closed_at', $this->columns( 'stories' ), 'The upgrade did not put the column back.' );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT one_agent FROM ' . Schema::table( 'projects' ) . " WHERE pkey = 'OLD'" ), 'A project from before version 8 should keep the review rule.' );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT private FROM ' . Schema::table( 'projects' ) . " WHERE pkey = 'OLD'" ), 'A project from before version 11 should stay shared.' );
		$this->assertContains( 'user_id', $this->columns( 'project_members' ), 'The upgrade did not make the members list.' );
		$this->assertSame( 'OLD', \Dispatch\Service\Projects::get( new \Dispatch\Actor( self::factory()->user->create( array( 'role' => \Dispatch\Roles::MEMBER ) ), 'x' ), 'OLD' )['key'], 'A Dispatch user should see a project from before private projects.' );
		// Version 9 (DSP-71): a project from before it gets its standing epic for bugs and small things.
		$old = (int) $wpdb->get_var( 'SELECT id FROM ' . Schema::table( 'projects' ) . " WHERE pkey = 'OLD'" );
		$this->assertSame( 'OLD-0', \Dispatch\Service\Projects::get( new \Dispatch\Actor( self::factory()->user->create( array( 'role' => \Dispatch\Roles::OWNER ) ), 'x' ), 'OLD' )['standing_epic'], 'The upgrade gave the old project no standing epic.' );
		// Version 43 (DSP-167): a project from before it gets item 1 of its Dispatch core memory.
		$this->assertSame( array( \Dispatch\Service\CoreMemory::FIRST ), $wpdb->get_col( 'SELECT text FROM ' . Schema::table( 'core_memory' ) . " WHERE project_id = $old AND fixed = 1 AND position = 1" ), 'The upgrade gave the old project no item 1.' );
		foreach ( array( 'entries' => 'story_id IN (SELECT id FROM ' . Schema::table( 'stories' ) . " WHERE project_id = $old)", 'history' => "project_id = $old", 'stories' => "project_id = $old", 'core_memory' => "project_id = $old" ) as $table => $where ) {
			$wpdb->query( 'DELETE FROM ' . Schema::table( $table ) . " WHERE $where" );
		}
		$wpdb->query( 'DELETE FROM ' . Schema::table( 'projects' ) . " WHERE pkey = 'OLD'" );
		$wpdb->query( 'ALTER TABLE ' . Schema::table( 'stories' ) . ' ADD COLUMN actual_tokens bigint(20) unsigned DEFAULT NULL' );
		update_option( Schema::OPTION, Schema::VERSION - 1 );
		Schema::maybe_upgrade();
		$this->assertNotContains( 'actual_tokens', $this->columns( 'stories' ), 'The upgrade should drop the reported tokens.' );
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::OPTION ) );

		// Changing a table commits MariaDB's open transaction, so the test's rollback can't undo what came before it.
		// Commit the current version too, so the next test starts from a current database.
		$wpdb->query( 'COMMIT' );
	}

	public function test_no_upgrade_runs_when_the_database_is_current() {
		update_option( Schema::OPTION, Schema::VERSION );
		$ran = false;
		add_filter( 'dbdelta_queries', function ( $q ) use ( &$ran ) {
			$ran = true;
			return $q;
		} );
		Schema::maybe_upgrade();
		$this->assertFalse( $ran, 'dbDelta ran although the schema version is current.' );
	}
}
