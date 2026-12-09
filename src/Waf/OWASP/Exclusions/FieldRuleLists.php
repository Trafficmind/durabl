<?php
namespace Durabl\Plugin\Waf\OWASP\Exclusions;

defined( 'ABSPATH' ) || exit;

/**
 * The rule lists shared by fields of one kind across WordPress's forms, each rule set off by an
 * ordinary value of that kind. A field names its own list where no kind fits.
 */
final class FieldRuleLists {

	/**
	 * Free text with no SQL, shell or PHP sink in core (a comment, a biography, an excerpt):
	 * prose, with its quotes, dashes, "!!", smileys, a pasted URL or formula, letters outside
	 * ASCII and sentences that start with a command name ("Find", "Who", "Diff"). What it leaves
	 * unscored is a fragment, not an attack: a command name (932260 at level 1), and from level 2
	 * one with plain arguments (`bash -c id`, 932236), a function call (`floor(`, 942410), a
	 * comparison with a comment (`x'=email--`, 942520) or a statement with a comment
	 * (`DROP sampletable;--`, 942440). A whole injection, command line, traversal or PHP code still scores a critical
	 * rule at level 1 (942100, 942190, 942270, 932160, 930120, 933100, …).
	 */
	const PROSE = array( 920272, 920273, 931130, 932236, 932238, 932260, 932331, 933211, 942131, 942150, 942200, 942380, 942390, 942410, 942431, 942432, 942440, 942460, 942510, 942511, 942520 );

	/** A person's name (`sanitize_text_field()`): accented letters, spaces, a hyphen or an apostrophe. */
	const PERSON = array( 920272, 920273, 942432, 942460 );

	/** A user's own website (`esc_url_raw()`), off this site by purpose. */
	const URL = array( 920273, 931130, 932190, 942432 );

	/**
	 * A title, a term's name or an image's alternative text: words, an apostrophe, a quote,
	 * letters outside ASCII ("Café menu", a Cyrillic or Greek title; 920272, and 942460 for a run
	 * of them).
	 */
	const TITLE = array( 920272, 920273, 942432, 942460, 942511 );

	/**
	 * A list of tag names in the tag box: the title kind, and 942200 for a comma and a space
	 * before a word (`tea, home`), as a user types it into the box's field without JavaScript
	 * (core prints the list joined by a bare comma, and `tags-box.js` cleans what it adds).
	 */
	const TAGS = array( 920272, 920273, 942200, 942432, 942460, 942511 );

	/**
	 * A post's slug as the edit screen sends it, decoded (`editable_slug`): letters outside ASCII
	 * (920272, and 942460 for a run of them) and the hyphens between seven or more words
	 * (942431). WordPress sanitises it (`sanitize_title()`).
	 */
	const SLUG = array( 920272, 942431, 942460 );

	/**
	 * Short text in the site's language with no other mark of its own: a button label or a
	 * placeholder core prints translated ("Mettre à jour", "Nom de la nouvelle catégorie"), a
	 * custom field's value. Letters outside ASCII only (920272, and 942460 for a run of them).
	 */
	const LETTERS = array( 920272, 942460 );

	/**
	 * Search terms: `WP_Query` binds them through `$wpdb->prepare()` and `esc_like()`. Command
	 * names ("cat food", "diff between"), comparisons, quotes and URLs are ordinary searches.
	 * WordPress reads `s` on every front-controller request, so the list holds on any page. What
	 * it leaves unscored is a fragment, not an attack: a command name (932260 at level 1), and
	 * from level 2 one with plain arguments (`wget http://x/y`) or a SQL fragment with no
	 * injection around it (`1 is not 2`). A whole injection, command line, traversal or PHP code
	 * still scores a critical rule at level 1 (942100, 942190, 942270, 932160, 930120, 933100, …).
	 */
	const QUERY = array( 920273, 931130, 932236, 932238, 932260, 942131, 942200, 942380, 942390, 942432, 942511 );

	/**
	 * The editor's content (block markup, classic editor HTML, widget text, a term description):
	 * every XSS rule that reads an argument, since the editor's own markup is what they detect and
	 * WordPress filters the saved markup itself (kses) for a user without `unfiltered_html`; and
	 * the other rules ordinary content sets off: block comments and their JSON attributes, links,
	 * tables, quotes, `--` and "order by" in prose, a SQL or PHP code sample. What stays unscored
	 * in a shortcode or block attribute is what those rules catch alone: command substitution
	 * (`$(id)`), quote or backslash-obfuscated shell, a remote URL, a SQL fragment (`1 xor 1`);
	 * they also fire on ordinary content (`</a> (2025)`, any off-site link). A whole injection, a
	 * command line after a separator, a path traversal or PHP code still scores (942100, 942190,
	 * 942270, 932160, 932235, 930100, 930120, 933100, …). Block-comment JSON attributes
	 * (`{"url":"javascript:…"}`) are not filtered by kses and rely on each block's own escaping.
	 */
	const CONTENT = array(
		920272,
		920273,
		931130,
		932130,
		932190,
		932200,
		932240,
		932331,
		932370,
		941100,
		941110,
		941120,
		941130,
		941140,
		941150,
		941160,
		941170,
		941180,
		941181,
		941190,
		941200,
		941210,
		941220,
		941230,
		941240,
		941250,
		941260,
		941270,
		941280,
		941290,
		941300,
		941310,
		941320,
		941330,
		941340,
		941350,
		941360,
		941370,
		941380,
		941390,
		941400,
		942120,
		942131,
		942180,
		942200,
		942210,
		942260,
		942330,
		942340,
		942370,
		942380,
		942390,
		942430,
		942431,
		942432,
		942440,
		942460,
		942480,
		942490,
		942511,
		942520,
	);
}
