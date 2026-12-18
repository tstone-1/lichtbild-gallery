<?php
/**
 * Asserts every translatable string in the plugin has a German translation.
 *
 *     php tests/i18n-test.php
 *
 * A translation catalogue rots the moment someone adds a string and does not translate it, and
 * nothing about that is visible: the untranslated string simply renders in English next to
 * German ones. This is the guard, and it deliberately needs no gettext binaries so it can run
 * anywhere the rest of the suite does.
 *
 * Strings are extracted with PHP's own tokenizer rather than a regular expression. That is not
 * fastidiousness — the catalogue holds 32 strings that span several source lines, and a
 * line-oriented regex silently drops every one of them. Getting that wrong the first time is
 * what suggested writing this at all: the first extraction pass reported 153 of 180 strings and
 * looked complete.
 *
 * @package Lichtbild\Tests
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals

ini_set( 'display_errors', 'stderr' );

$root = dirname( __DIR__ );

/** Functions whose first argument is a translatable string. */
$single = array( '__', '_e', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e' );

/** Functions whose first two arguments are the singular and the plural. */
$plural = array( '_n', '_nx' );

/** Functions whose first argument is the string and second is a context. */
$context = array( '_x', 'esc_html_x', 'esc_attr_x' );

/**
 * Extracts every translatable literal from one PHP file.
 *
 * Only literal single- or double-quoted strings are collected. A call whose argument is a
 * variable or a concatenation cannot be extracted by any tool, including `xgettext`, and is
 * reported separately rather than silently skipped — an unextractable string is untranslatable,
 * which is a defect in the source rather than in this file.
 *
 * @param string $path      File to read.
 * @param array  $single    Function names taking one string.
 * @param array  $plural    Function names taking singular and plural.
 * @param array  $context   Function names taking a string and a context.
 * @param array  $dynamic   Collects `file:line` for calls whose argument is not a literal.
 * @param array  $domains   Collects the text domain of every call, keyed by `file:line (function)`.
 *
 * @return string[] The literals found, in source order.
 */
function lichtbild_extract( $path, array $single, array $plural, array $context, array &$dynamic, array &$domains = array() ) {
	$tokens = token_get_all( (string) file_get_contents( $path ) );
	$found  = array();
	$names  = array_merge( $single, $plural, $context );
	$count  = count( $tokens );

	for ( $i = 0; $i < $count; $i++ ) {
		$token = $tokens[ $i ];

		if ( ! is_array( $token ) || T_STRING !== $token[0] || ! in_array( $token[1], $names, true ) ) {
			continue;
		}

		// A method or property of the same name is not a translation call.
		for ( $back = $i - 1; $back >= 0; $back-- ) {
			if ( is_array( $tokens[ $back ] ) && T_WHITESPACE === $tokens[ $back ][0] ) {
				continue;
			}

			break;
		}

		if ( $back >= 0 && is_array( $tokens[ $back ] ) &&
			in_array( $tokens[ $back ][0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ), true ) ) {
			continue;
		}

		$domains[ basename( $path ) . ':' . $token[2] . ' (' . $token[1] . ')' ] = lichtbild_last_argument( $tokens, $i );

		// How many leading arguments of this call are translatable strings.
		$contextual = in_array( $token[1], $context, true );
		$wanted = $contextual || in_array( $token[1], $plural, true ) ? 2 : 1;
		$taken  = 0;

		for ( $j = $i + 1; $j < $count && $taken < $wanted; $j++ ) {
			$next = $tokens[ $j ];

			if ( is_array( $next ) && T_WHITESPACE === $next[0] ) {
				continue;
			}

			if ( '(' === $next || ',' === $next ) {
				continue;
			}

			if ( is_array( $next ) && T_CONSTANT_ENCAPSED_STRING === $next[0] ) {
				$raw = $next[1];
				// Undo PHP's own quoting to get the value gettext would see.
				$found[] = "'" === $raw[0]
					? str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), substr( $raw, 1, -1 ) )
					: stripcslashes( substr( $raw, 1, -1 ) );
				if ( $contextual && 1 === $taken ) {
					$label   = array_pop( $found );
					$found[] = $label . "\x04" . array_pop( $found );
				}
				$taken++;

				continue;
			}

			$dynamic[] = basename( $path ) . ':' . $token[2] . ' (' . $token[1] . ')';

			break;
		}
	}

	return $found;
}

/**
 * Returns the last argument of the call whose name is at `$at`, as source text.
 *
 * The text domain is the last argument of every translation function, and the stubs the render
 * suite runs on ignore it, as do the catalogue checks above, which read only the strings. A call
 * naming another domain extracts and translates like any other and then renders in English on
 * the site, because WordPress looks its string up in a catalogue that does not exist.
 *
 * @param array $tokens Tokens of the file.
 * @param int   $at     Index of the function name.
 *
 * @return string The last top-level argument, trimmed.
 */
function lichtbild_last_argument( array $tokens, $at ) {
	$depth = 0;
	$last  = '';

	for ( $j = $at + 1, $count = count( $tokens ); $j < $count; $j++ ) {
		$text = is_array( $tokens[ $j ] ) ? $tokens[ $j ][1] : $tokens[ $j ];

		if ( in_array( $text, array( '(', '[', '{' ), true ) || ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
			$depth++;

			if ( 1 === $depth ) {
				continue;
			}
		} elseif ( in_array( $text, array( ')', ']', '}' ), true ) ) {
			$depth--;

			if ( 0 === $depth ) {
				break;
			}
		} elseif ( 1 === $depth && ',' === $text ) {
			$last = '';

			continue;
		}

		if ( $depth >= 1 ) {
			$last .= $text;
		}
	}

	return trim( $last );
}

/**
 * Reads gettext entries, keeping contexts and each German plural form separate.
 *
 * @param string $path Catalogue to read.
 * @return array{ids:array,empty:array,fuzzy:array} Keys and translation gaps.
 */
function lichtbild_catalogue( $path ) {
	$result = array( 'ids' => array(), 'empty' => array(), 'fuzzy' => array() );

	foreach ( preg_split( '/\R\h*\R/u', str_replace( "\r\n", "\n", file_get_contents( $path ) ) ) as $block ) {
		$fields = array();
		$key    = null;
		foreach ( explode( "\n", $block ) as $line ) {
			if ( preg_match( '/^(msgctxt|msgid(?:_plural)?|msgstr(?:\[\d+\])?) "(.*)"$/', $line, $match ) ) {
				$key            = $match[1];
				$fields[ $key ] = stripcslashes( $match[2] );
			} elseif ( null !== $key && preg_match( '/^"(.*)"$/', $line, $match ) ) {
				$fields[ $key ] .= stripcslashes( $match[1] );
			}
		}

		if ( '' === ( $fields['msgid'] ?? '' ) ) {
			continue; // Header or comments.
		}

		$prefix = isset( $fields['msgctxt'] ) ? $fields['msgctxt'] . "\x04" : '';
		$id     = $prefix . $fields['msgid'];
		$result['ids'][ $id ] = true;
		$forms = array( 'msgstr' );
		if ( isset( $fields['msgid_plural'] ) ) {
			$result['ids'][ $prefix . $fields['msgid_plural'] ] = true;
			$forms = array( 'msgstr[0]', 'msgstr[1]' );
		}

		if ( preg_match( '/^#,.*\bfuzzy\b/m', $block ) ) {
			$result['fuzzy'][] = $id;
		}
		foreach ( $forms as $form ) {
			if ( '' === trim( $fields[ $form ] ?? '' ) ) {
				$result['empty'][] = $id . ' ' . $form;
			}
		}
	}

	return $result;
}

/**
 * Returns the strings WordPress translates out of one block's metadata.
 *
 * These reach a user without ever appearing in a `__()` call: `register_block_type()` runs the
 * metadata through `translate_settings_using_i18n_schema()`, which applies `_x()` with the
 * contexts core's own `block-i18n.json` names — `block title`, `block description`,
 * `block keyword`. So a `block.json` is a **source file for translation**, and an extractor
 * that reads only PHP reports every one of these as an orphan sitting in the catalogue, which
 * is the tell of a catalogue nobody regenerated rather than of strings nobody needs.
 *
 * Translation happens only when the metadata declares a `textdomain`. Without one, core skips
 * the whole schema silently, so the missing key is reported here as a failure rather than left
 * to be discovered by a German editor reading "Lichtbild Gallery" in the inserter.
 *
 * @param string $path     Path to a `block.json`.
 * @param array  $problems Collects a description of anything that makes the file untranslatable.
 *
 * @return string[] The translatable literals.
 */
function lichtbild_block_strings( $path, array &$problems ) {
	$meta = json_decode( (string) file_get_contents( $path ), true );

	if ( ! is_array( $meta ) ) {
		$problems[] = basename( dirname( $path ) ) . '/block.json is not valid JSON';

		return array();
	}

	if ( empty( $meta['textdomain'] ) ) {
		$problems[] = basename( dirname( $path ) ) . '/block.json declares no textdomain, so none of it is translated';
	}

	$out = array();

	foreach ( array( 'title', 'description' ) as $key ) {
		if ( ! empty( $meta[ $key ] ) ) {
			$out[] = 'block ' . $key . "\x04" . $meta[ $key ];
		}
	}

	foreach ( (array) ( $meta['keywords'] ?? array() ) as $keyword ) {
		$out[] = "block keyword\x04" . $keyword;
	}

	return $out;
}

/**
 * Returns the plugin-header fields WordPress runs through the textdomain.
 *
 * `_get_plugin_data_markup_translate()` translates the header WordPress shows on the Plugins
 * screen, so those lines are translatable source too — and they live in a **comment**, which is
 * the one place a tokenizer walking `__()` calls structurally cannot look. Left out, all four
 * sat in the catalogue and were reported as orphans "no longer in the source", which is both
 * false and the kind of permanent warning that teaches people to stop reading warnings.
 *
 * The field list matches what `wp i18n make-pot` extracts, because the catalogue is generated
 * with it and a check that disagreed with the generator would fail on every regeneration.
 *
 * @param string $path Plugin bootstrap file.
 *
 * @return string[] The header values, in file order.
 */
function lichtbild_header_strings( $path ) {
	$head   = substr( (string) file_get_contents( $path ), 0, 8192 );
	$wanted = array( 'Plugin Name', 'Plugin URI', 'Description', 'Author' );
	$out    = array();

	foreach ( $wanted as $field ) {
		if ( preg_match( '/^[ \t\/*#@]*' . preg_quote( $field, '/' ) . ':(.*)$/mi', $head, $match ) ) {
			$value = trim( $match[1] );

			if ( '' !== $value ) {
				$out[] = $value;
			}
		}
	}

	return $out;
}

$files = array_merge( glob( $root . '/includes/*.php' ), array( $root . '/lichtbild-gallery.php' ) );
sort( $files );

$dynamic = array();
$domains = array();
$source  = array();

foreach ( $files as $file ) {
	foreach ( lichtbild_extract( $file, $single, $plural, $context, $dynamic, $domains ) as $string ) {
		$source[ $string ] = true;
	}
}

// Every call names this plugin's domain, as a literal. Printed as a count first because an
// extractor that stopped finding calls would otherwise report no wrong domain at all.
$wrong_domain = array_filter(
	$domains,
	static function ( $domain ) {
		return "'lichtbild-gallery'" !== $domain;
	}
);

printf( "text domains read:   %d calls\n", count( $domains ) );

$header = lichtbild_header_strings( $root . '/lichtbild-gallery.php' );

foreach ( $header as $string ) {
	$source[ $string ] = true;
}

// Stated rather than assumed: the four fields are read out of a comment by a regular
// expression, so "found nothing" and "the header has no Description" look identical, and an
// empty result would quietly turn all four into orphans again.
printf( "plugin header fields: %d\n", count( $header ) );

$blocks   = glob( $root . '/blocks/*/block.json' );
$problems = array();

sort( $blocks );

foreach ( $blocks as $block ) {
	foreach ( lichtbild_block_strings( $block, $problems ) as $string ) {
		$source[ $string ] = true;
	}
}

printf( "block metadata files: %d\n", count( $blocks ) );

$po  = $root . '/languages/lichtbild-gallery-de_DE.po';
$pot = $root . '/languages/lichtbild-gallery.pot';
$ok  = true;

printf( "source strings:      %d\n", count( $source ) );

foreach ( array( 'lichtbild-gallery.pot' => $pot, 'lichtbild-gallery-de_DE.po' => $po ) as $label => $path ) {
	if ( ! is_readable( $path ) ) {
		printf( "[FAIL] %s is missing\n", $label );
		$ok = false;

		continue;
	}

	$parsed    = lichtbild_catalogue( $path );
	if ( $po === $path ) {
		$gaps = $parsed;
	}
	$catalogue = $parsed['ids'];
	$missing   = array_diff_key( $source, $catalogue );
	$orphaned  = array_diff_key( $catalogue, $source );

	printf( "%-20s %d strings, %d missing, %d orphaned\n", $label . ':', count( $catalogue ), count( $missing ), count( $orphaned ) );

	foreach ( $missing as $string => $unused ) {
		printf( "  [FAIL] not in %s: %s\n", $label, substr( $string, 0, 70 ) );
		$ok = false;
	}

	// An orphan is a string deleted from the source but left in the catalogue. Harmless at
	// runtime and reported anyway: it is the tell that the catalogue was not regenerated, which
	// is also how a *missing* one gets in.
	foreach ( $orphaned as $string => $unused ) {
		printf( "  [WARN] no longer in the source: %s\n", substr( $string, 0, 70 ) );
	}
}

if ( ! isset( $gaps ) ) {
	exit( 1 );
}

printf( "untranslated:        %d\nfuzzy:               %d\n", count( $gaps['empty'] ), count( $gaps['fuzzy'] ) );

foreach ( array_merge( $gaps['empty'], $gaps['fuzzy'] ) as $string ) {
	printf( "  [FAIL] renders in English: %s\n", substr( $string, 0, 70 ) );
	$ok = false;
}

// A call whose argument is a variable cannot be extracted by any tool, so it can never be
// translated. Reported as a failure rather than a note: it is a defect in the source.
if ( ! empty( $dynamic ) ) {
	printf( "non-literal calls:   %d\n", count( $dynamic ) );

	foreach ( $dynamic as $where ) {
		printf( "  [FAIL] not a literal, so untranslatable: %s\n", $where );
		$ok = false;
	}
}

foreach ( $problems as $problem ) {
	printf( "  [FAIL] %s\n", $problem );
	$ok = false;
}

if ( 0 === count( $domains ) ) {
	printf( "[FAIL] wrong text domain check read no calls\n" );
	$ok = false;
}

foreach ( $wrong_domain as $where => $domain ) {
	printf( "[FAIL] wrong text domain %s in %s\n", '' === $domain ? '(none)' : $domain, $where );
	$ok = false;
}

// The compiled catalogue is what WordPress actually reads. A .po with no .mo beside it is a
// translation nobody sees, which is indistinguishable from no translation at all.
if ( ! is_readable( $root . '/languages/lichtbild-gallery-de_DE.mo' ) ) {
	printf( "  [FAIL] lichtbild-gallery-de_DE.mo is missing; the .po alone is never read\n" );
	$ok = false;
}

printf( "\n%s\n", $ok ? 'i18n: complete' : 'i18n: INCOMPLETE' );

exit( $ok ? 0 : 1 );
