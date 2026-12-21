<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Db;
use Dispatch\Error;

/**
 * A project's record fields (DSP-250): each a label and a type, set by the project's owner or lead, so every record of
 * the project can carry a value for it (a library item's rarity, a run's dataset). Each value is checked against its
 * type and kept as shown and, where it has one, as a number (RecordFields::clean), so records sort and filter by any
 * field: a number by its value, a choice by its place in the list, yes before no, a date by the calendar.
 */
final class RecordFields {

	/** text: a line or a few; longtext: paragraphs; choice: one of its choices; link: web addresses, one a line. */
	const TYPES = array( 'text', 'longtext', 'number', 'choice', 'yesno', 'link', 'date' );
	/** The most fields a project has. */
	const MAX = 60;
	const LABEL_MAX = 80;
	const CHOICES_MAX = 100;
	const TEXT_MAX = 2000;
	const LONG_MAX = 20000;

	/** A project's fields, in order: id, slug, label, type, choices. */
	public static function of( int $project_id ): array {
		return array_map( fn( $r ) => array(
			'id'      => (int) $r['id'],
			'slug'    => $r['slug'],
			'label'   => $r['label'],
			'type'    => $r['type'],
			'choices' => 'choice' === $r['type'] ? (array) json_decode( $r['choices'], true ) : array(),
		), Db::rows( 'SELECT * FROM {record_fields} WHERE project_id = %d ORDER BY sort_order, id', $project_id ) );
	}

	/** What the tools show of the fields: label, slug and type, and a choice field's choices. */
	public static function shape( array $defs ): array {
		return array_map( fn( $f ) => array( 'label' => $f['label'], 'slug' => $f['slug'], 'type' => $f['type'] ) + ( 'choice' === $f['type'] ? array( 'choices' => $f['choices'] ) : array() ), $defs );
	}

	/** The field named, by its label or slug in any case; null when there's none. */
	public static function find( array $defs, string $name ): ?array {
		$want = self::slug( $name );
		foreach ( $defs as $f ) {
			if ( $f['slug'] === $want || 0 === strcasecmp( $f['label'], trim( $name ) ) ) {
				return $f;
			}
		}
		return null;
	}

	/** A label as a slug: lower case, letters and digits, _ between words. */
	public static function slug( string $label ): string {
		return trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( remove_accents( trim( $label ) ) ) ), '_' );
	}

	/**
	 * Adds, changes or removes fields, from a list of {label, type, choices} (a JSON string or a list): a label the
	 * project lacks is added at the end; one it has is changed (type, choices; rename: a new label); remove: true takes
	 * it off with its values. A change every value already kept can't take is refused, naming a record that has one.
	 */
	public static function define( array $project, $list ): array {
		$list = is_string( $list ) ? json_decode( $list, true ) : $list;
		if ( ! is_array( $list ) || ( $list && ! array_is_list( $list ) ) ) {
			throw new Error( 'invalid', 'fields is a list of {label, type, choices}; rename: a new label; remove: true takes one off.', 400 );
		}
		$pid = (int) $project['id'];
		foreach ( $list as $item ) {
			$item  = is_array( $item ) ? $item : array( 'label' => (string) $item );
			$label = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $item['label'] ?? '' ) ) );
			if ( '' === $label ) {
				throw new Error( 'invalid', 'Each field needs a label, like "Rarity".', 400 );
			}
			$had = self::find( self::of( $pid ), $label );
			if ( ! empty( $item['remove'] ) ) {
				if ( $had ) {
					Db::delete( 'record_values', array( 'field_id' => $had['id'] ) );
					Db::delete( 'record_fields', array( 'id' => $had['id'] ) );
				}
				continue;
			}
			$type = strtolower( trim( (string) ( $item['type'] ?? ( $had['type'] ?? 'text' ) ) ) );
			$type = array( 'yes/no' => 'yesno', 'bool' => 'yesno', 'boolean' => 'yesno', 'url' => 'link', 'long text' => 'longtext', 'choices' => 'choice' )[ $type ] ?? $type;
			if ( ! in_array( $type, self::TYPES, true ) ) {
				throw new Error( 'invalid', "$label: a field's type is one of " . implode( ', ', self::TYPES ) . '.', 400 );
			}
			$choices = 'choice' === $type ? self::choices( $label, $item['choices'] ?? ( $had['choices'] ?? array() ) ) : array();
			$new     = isset( $item['rename'] ) ? self::label( (string) $item['rename'] ) : self::label( $label );
			$clash   = self::find( self::of( $pid ), $new );
			if ( $clash && ( ! $had || $clash['id'] !== $had['id'] ) ) {
				throw new Error( 'duplicate', "There's already a field called {$clash['label']}.", 409 );
			}
			$row = array( 'slug' => self::slug( $new ), 'label' => $new, 'type' => $type, 'choices' => wp_json_encode( $choices ) );
			if ( '' === $row['slug'] ) {
				throw new Error( 'invalid', "$new: a field's label needs a letter or a digit.", 400 );
			}
			if ( in_array( $row['slug'], array( 'status', 'title', 'parent', 'number', 'id', 'updated', 'created', 'epic', 'files' ), true ) ) {
				throw new Error( 'invalid', "$new is one of a record's own: name the field something else.", 400 );
			}
			if ( ! $had ) {
				if ( count( self::of( $pid ) ) >= self::MAX ) {
					throw new Error( 'too_many', 'A project has at most ' . self::MAX . ' fields.', 400 );
				}
				Db::insert( 'record_fields', $row + array( 'project_id' => $pid, 'sort_order' => 1 + (int) Db::value( 'SELECT MAX(sort_order) FROM {record_fields} WHERE project_id = %d', $pid ) ) );
				continue;
			}
			if ( $type !== $had['type'] || $choices !== $had['choices'] ) { // every value kept must fit the new kind
				$def = array( 'label' => $new, 'type' => $type, 'choices' => $choices );
				foreach ( Db::rows( 'SELECT v.record_id, v.value, r.number FROM {record_values} v JOIN {records} r ON r.id = v.record_id WHERE v.field_id = %d', $had['id'] ) as $v ) {
					try {
						[ $value, $num ] = self::clean( $def, $v['value'] );
					} catch ( Error $e ) {
						throw new Error( 'in_use', "R{$v['number']} has {$had['label']} \"{$v['value']}\", which the change can't keep: " . $e->getMessage() . ' Change that value first.', 409 );
					}
					Db::update( 'record_values', array( 'value' => $value, 'num' => $num ), array( 'record_id' => (int) $v['record_id'], 'field_id' => $had['id'] ) );
				}
			}
			Db::update( 'record_fields', $row, array( 'id' => $had['id'] ) );
		}
		return self::of( $pid );
	}

	/**
	 * A value checked against its field: [as shown, as a number or null], or null to clear it ('' or null). Refused in
	 * words saying what the field takes.
	 */
	public static function clean( array $field, $value ): ?array {
		$label = $field['label'];
		if ( is_bool( $value ) && 'yesno' === $field['type'] ) {
			return $value ? array( 'Yes', 1.0 ) : array( 'No', 0.0 );
		}
		if ( is_array( $value ) ) {
			$value = implode( "\n", array_map( 'strval', $value ) );
		}
		$value = trim( str_replace( "\r", '', (string) $value ) );
		if ( '' === $value ) {
			return null;
		}
		switch ( $field['type'] ) {
			case 'number':
				$n = str_replace( array( ',', '$', '£', '€', ' ' ), '', $value );
				if ( ! is_numeric( $n ) ) {
					throw new Error( 'invalid', "$label takes a number; \"$value\" isn't one.", 400 );
				}
				$n = (float) $n;
				return array( rtrim( rtrim( number_format( $n, 6, '.', '' ), '0' ), '.' ), $n );
			case 'choice':
				foreach ( $field['choices'] as $i => $c ) {
					if ( 0 === strcasecmp( $c, $value ) ) {
						return array( $c, (float) ( $i + 1 ) );
					}
				}
				throw new Error( 'invalid', "$label is one of " . implode( ', ', $field['choices'] ) . "; \"$value\" isn't one.", 400 );
			case 'yesno':
				$yes = in_array( strtolower( $value ), array( 'yes', 'y', 'true', '1', 'on' ), true );
				if ( ! $yes && ! in_array( strtolower( $value ), array( 'no', 'n', 'false', '0', 'off' ), true ) ) {
					throw new Error( 'invalid', "$label is yes or no; \"$value\" is neither.", 400 );
				}
				return $yes ? array( 'Yes', 1.0 ) : array( 'No', 0.0 );
			case 'link':
				$links = preg_split( '/\s+/', $value );
				foreach ( $links as $l ) {
					if ( ! preg_match( '#^https?://[^\s/$.?\#][^\s]*$#i', $l ) ) {
						throw new Error( 'invalid', "$label takes web addresses (https://...), one a line; \"$l\" isn't one.", 400 );
					}
				}
				return array( implode( "\n", $links ), null );
			case 'date':
				if ( ! preg_match( '/^(\d{4})(?:-(\d{1,2})(?:-(\d{1,2}))?)?$/', $value, $m ) || ( isset( $m[3] ) && ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) || ( isset( $m[2] ) && ( (int) $m[2] < 1 || (int) $m[2] > 12 ) ) ) {
					throw new Error( 'invalid', "$label takes a date: 2026, 2026-12 or 2026-12-21; \"$value\" isn't one. A rough one (c.1885) goes in a text field.", 400 );
				}
				$shown = $m[1] . ( isset( $m[2] ) ? sprintf( '-%02d', $m[2] ) : '' ) . ( isset( $m[3] ) ? sprintf( '-%02d', $m[3] ) : '' );
				return array( $shown, (float) ( (int) $m[1] * 10000 + (int) ( $m[2] ?? 0 ) * 100 + (int) ( $m[3] ?? 0 ) ) );
			default: // text, longtext
				$max = 'longtext' === $field['type'] ? self::LONG_MAX : self::TEXT_MAX;
				if ( mb_strlen( $value ) > $max ) {
					throw new Error( 'invalid', "$label is at most $max characters" . ( 'text' === $field['type'] ? ' (a long text field takes more).' : '.' ), 400 );
				}
				return array( $value, null );
		}
	}

	/**
	 * Sets a record's values ({label or slug: value}; '' or null clears one), each checked first, so none is kept when
	 * one is refused. Returns the record's field text, for search.
	 */
	public static function set( int $record_id, array $defs, $values ): string {
		$values = is_string( $values ) ? json_decode( $values, true ) : $values;
		if ( ! is_array( $values ) || ( $values && array_is_list( $values ) ) ) {
			throw new Error( 'invalid', 'fields is an object: {"Rarity": "R-5", "Value": 150}.', 400 );
		}
		$clean = array();
		foreach ( $values as $name => $value ) {
			$f = self::find( $defs, (string) $name );
			if ( ! $f ) {
				throw new Error( 'invalid', "There's no field $name." . ( $defs ? ' Fields: ' . implode( ', ', array_column( $defs, 'label' ) ) . '.' : ' The project has no fields yet: its owner or lead adds them (update_project records.fields).' ), 400 );
			}
			$clean[ $f['id'] ] = self::clean( $f, $value );
		}
		foreach ( $clean as $field_id => $c ) {
			Db::delete( 'record_values', array( 'record_id' => $record_id, 'field_id' => $field_id ) );
			if ( null !== $c ) {
				Db::insert( 'record_values', array( 'record_id' => $record_id, 'field_id' => $field_id, 'value' => $c[0], 'num' => $c[1] ) );
			}
		}
		return implode( "\n", array_column( Db::rows( 'SELECT value FROM {record_values} WHERE record_id = %d', $record_id ), 'value' ) );
	}

	/** The records' values, by record id: {slug: value}, in the fields' order, set ones only. */
	public static function values( array $record_ids, array $defs ): array {
		$out = array_fill_keys( array_map( 'intval', $record_ids ), array() );
		if ( ! $record_ids || ! $defs ) {
			return $out;
		}
		$slug = array_column( $defs, 'slug', 'id' );
		$rows = Db::rows( 'SELECT record_id, field_id, value FROM {record_values} WHERE record_id IN (' . implode( ',', array_map( 'intval', $record_ids ) ) . ')' );
		$got  = array();
		foreach ( $rows as $r ) {
			$got[ (int) $r['record_id'] ][ (int) $r['field_id'] ] = $r['value'];
		}
		foreach ( $out as $id => $_ ) {
			foreach ( $slug as $fid => $s ) {
				if ( isset( $got[ $id ][ $fid ] ) ) {
					$out[ $id ][ $s ] = $got[ $id ][ $fid ];
				}
			}
		}
		return $out;
	}

	private static function label( string $label ): string {
		$label = trim( (string) preg_replace( '/\s+/u', ' ', $label ) );
		if ( '' === $label || mb_strlen( $label ) > self::LABEL_MAX ) {
			throw new Error( 'invalid', 'A field\'s label is 1 to ' . self::LABEL_MAX . ' characters.', 400 );
		}
		return $label;
	}

	/** A choice field's choices: a list (or one a line, or comma-separated), each once, in order. */
	private static function choices( string $label, $choices ): array {
		if ( is_string( $choices ) ) {
			$choices = preg_split( str_contains( $choices, "\n" ) ? '/\n/' : '/,/', $choices );
		}
		$out = array();
		foreach ( (array) $choices as $c ) {
			$c = trim( (string) $c );
			if ( '' !== $c && ! in_array( strtolower( $c ), array_map( 'strtolower', $out ), true ) ) {
				$out[] = mb_substr( $c, 0, 100 );
			}
		}
		if ( ! $out || count( $out ) > self::CHOICES_MAX ) {
			throw new Error( 'invalid', "$label is a choice field: give its choices, in order (1 to " . self::CHOICES_MAX . ').', 400 );
		}
		return $out;
	}
}
