import { __ } from 'lib/i18n';

/**
 * Pure helpers for the Visitor Lockout message: whether it says anything, which
 * links and images the editor may insert, and the page the preview shows.
 */

// What the editor's block menu can turn a line into, in menu order.
export const BLOCK_TAGS = [ 'p', 'h2', 'h3' ];

/**
 * Whether a message would show visitors nothing: no text and no image.
 *
 * @param {string} html the message
 * @return {boolean} whether it is blank
 */
export const isBlankMessage = ( html ) => {
	const markup = String( html ?? '' );
	if ( /<img\b/i.test( markup ) ) {
		return false;
	}
	return (
		'' ===
		markup
			.replace( /<[^>]*>/g, '' )
			.replace( /&nbsp;/g, ' ' ) // `trim()` drops a literal one
			.trim()
	);
};

/**
 * The address a link or an image may point at: an absolute http(s) URL, or
 * for a link also a `mailto:` one. Anything else (`javascript:`, `data:`) is
 * refused rather than inserted.
 *
 * @param {string}  value      what was typed
 * @param {boolean} allowEmail whether `mailto:` is accepted (links only)
 * @return {?string} the trimmed address, or null when it is refused
 */
export const safeUrl = ( value, allowEmail = false ) => {
	const url = String( value ?? '' ).trim();
	const pattern = allowEmail
		? /^(https?:\/\/|mailto:)\S+$/i
		: /^https?:\/\/\S+$/i;
	return pattern.test( url ) ? url : null;
};

// What the editor's own commands produce, and nothing else.
const ALLOWED_TAGS = [
	'P',
	'H2',
	'H3',
	'B',
	'STRONG',
	'I',
	'EM',
	'U',
	'UL',
	'OL',
	'LI',
	'BLOCKQUOTE',
	'A',
	'IMG',
	'BR',
	'DIV',
	'SPAN',
];

// Removed with everything inside them; any other unknown tag keeps its text.
const DROPPED_TAGS = [
	'SCRIPT',
	'STYLE',
	'IFRAME',
	'OBJECT',
	'EMBED',
	'TEMPLATE',
	'NOSCRIPT',
	'SVG',
	'MATH',
	'LINK',
	'META',
	'FORM',
];

const TEXT_ALIGN = /text-align:\s*(left|center|right|justify)/i;

// The attributes an allowed element keeps, each re-checked.
const keptAttributes = ( element ) => {
	const kept = {};
	const align = TEXT_ALIGN.exec( element.getAttribute( 'style' ) ?? '' );
	if ( align ) {
		kept.style = `text-align: ${ align[ 1 ].toLowerCase() };`;
	}
	if ( 'A' === element.tagName ) {
		const href = safeUrl( element.getAttribute( 'href' ), true );
		if ( href ) {
			kept.href = href;
		}
	}
	if ( 'IMG' === element.tagName ) {
		const src = safeUrl( element.getAttribute( 'src' ), false );
		if ( src ) {
			kept.src = src;
		}
		if ( element.hasAttribute( 'alt' ) ) {
			kept.alt = element.getAttribute( 'alt' );
		}
	}
	return kept;
};

const cleanNode = ( node ) => {
	Array.from( node.childNodes ).forEach( ( child ) => {
		if ( 3 === child.nodeType ) {
			return;
		}
		if ( 1 !== child.nodeType || DROPPED_TAGS.includes( child.tagName ) ) {
			child.remove();
			return;
		}
		cleanNode( child );
		if ( ! ALLOWED_TAGS.includes( child.tagName ) ) {
			child.replaceWith( ...child.childNodes );
			return;
		}
		const kept = keptAttributes( child );
		Array.from( child.attributes ).forEach( ( attribute ) =>
			child.removeAttribute( attribute.name )
		);
		Object.entries( kept ).forEach( ( [ name, value ] ) =>
			child.setAttribute( name, value )
		);
		if ( 'IMG' === child.tagName && ! kept.src ) {
			child.remove();
		}
	} );
};

/**
 * The message reduced to what the editor itself can make: the allowed tags,
 * http(s) links and images, `mailto:` links and text alignment. Every other
 * element, attribute and URL is dropped, so nothing in a stored message — or
 * one typed in the HTML view — can run once it is put into the page. Parsed in
 * an inert document, where no script runs and no image loads.
 *
 * @param {string} html the message
 * @return {string} the safe HTML
 */
export const sanitizeMessage = ( html ) => {
	const doc = new window.DOMParser().parseFromString(
		`<body>${ String( html ?? '' ) }</body>`,
		'text/html'
	);
	cleanNode( doc.body );
	return doc.body.innerHTML;
};

// Chrome turns a line inside a `<p>` into `<p><ul>…</ul></p>`, which no browser
// can render as written. Lift such blocks out of their paragraph — and only out
// of a paragraph still inside the editor, since lifting the first of two blocks
// moves the second up to the editor itself.
export const unwrapNestedBlocks = ( editor ) => {
	editor
		.querySelectorAll( 'p > ul, p > ol, p > blockquote, p > h2, p > h3' )
		.forEach( ( block ) => {
			const paragraph = block.parentNode;
			if (
				paragraph &&
				'P' === paragraph.tagName &&
				paragraph !== editor &&
				editor.contains( paragraph )
			) {
				paragraph.replaceWith( ...paragraph.childNodes );
			}
		} );
};

/**
 * The block tag a selection sits in, as the menu names it — `p` for anything
 * the menu does not offer (a list item, a quote, nothing selected).
 *
 * @param {string} value what `queryCommandValue( 'formatBlock' )` reported
 * @return {string} one of BLOCK_TAGS
 */
export const blockTagOf = ( value ) => {
	const tag = String( value ?? '' )
		.toLowerCase()
		.replace( /[<>]/g, '' );
	return BLOCK_TAGS.includes( tag ) ? tag : 'p';
};

/**
 * The page the preview shows: the message alone, centred on a blank page, as
 * the locked site serves it. It is drawn in the browser's own default colours,
 * since a document inside a frame cannot read this page's design tokens.
 *
 * @param {string} message the message HTML
 * @param {string} [title] the page title, "Service unavailable" by default
 * @return {string} a complete HTML document
 */
export const lockoutPreviewDocument = (
	message,
	title = __( 'Service unavailable' )
) =>
	[
		'<!doctype html><html><head><meta charset="utf-8">',
		'<meta name="viewport" content="width=device-width, initial-scale=1">',
		`<title>${ String( title ).replace( /[<>&]/g, '' ) }</title>`,
		'<style>',
		'body{margin:0;min-height:100vh;display:flex;align-items:center;',
		'justify-content:center;padding:24px;box-sizing:border-box;',
		'font:16px/1.5 Inter,system-ui,sans-serif}',
		'main{width:100%;max-width:640px}main>*{margin:0 0 12px}',
		'main>:last-child{margin-bottom:0}img{max-width:100%;height:auto}',
		'</style></head><body><main>',
		String( message ?? '' ),
		'</main></body></html>',
	].join( '' );
