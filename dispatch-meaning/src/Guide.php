<?php
namespace DispatchMeaning;
defined( 'ABSPATH' ) || exit;

/**
 * The "Search by meaning" section of Dispatch's guide for agents, added through Dispatch's dispatch_guide_sections
 * filter, so it is there only while this plugin is active. It is text for agents, in English like the rest of the
 * guide, and says nothing about any one install.
 */
final class Guide {

	public static function hook(): void {
		add_filter( 'dispatch_guide_sections', array( self::class, 'add' ) );
	}

	/** Adds the section to the add-ons' sections. */
	public static function add( $sections ): array {
		$sections   = is_array( $sections ) ? $sections : array();
		$sections[] = self::section();
		return $sections;
	}

	public static function section(): string {
		// phpcs:ignore PluginCheck.CodeAnalysis.Heredoc.NotAllowed -- Markdown for agents, never HTML
		return <<<'MD'
## Search by meaning

Dispatch Meaning Search is active on this site. While its model runs, `search` and `list_stories` with `query` find
things by meaning as well as by words: a story, doc, note or idea about the same thing in other words is found
without sharing a word with the query. A match both ways comes first, then the matches by words, then those by meaning alone;
a story's key in the query still comes first of all.

**When it falls back to words.** The model runs on the server and is started again by itself when it stops (after a
restart, say). Until it answers, search goes by words alone, and the answer says so in `by`:
"By words only: search by meaning is not running." An answer to a query without `by` used meaning too. Something just
written is found by its words at once and by its meaning within a few minutes, once the scheduled job has read it.

**When meaning helps:**

- Before filing a story, look for one that already says it: "the board is slow to open" finds "the queue page takes
  ten seconds to load".
- Finding the stories, notes and decisions related to the one you are on, written by someone else in other words.
- Describing the idea when you don't know its words: "agents losing what the person said" rather than guessing a
  title.

Exact words still do best for a key, a function's name or an error message: put them in the query as they are.

**Never call the model yourself.** It answers only Dispatch, on the server itself; go through `search` and
`list_stories`. The site's owner looks after it on the plugin's settings page, which says whether it is running.
MD;
	}
}
