/**
 * Short display names for the panel's content-type keys — the Figma axis
 * (node 3133-11935) uses lowercase compact labels: js, css, font, doc,
 * img, media. Falls back to the MIME subtype (or the raw key) for
 * anything unmapped.
 */
const CONTENT_TYPE_SHORT = {
	javascript: 'js',
	js: 'js',
	script: 'js',
	ecmascript: 'js',
	css: 'css',
	stylesheet: 'css',
	font: 'font',
	fonts: 'font',
	woff: 'font',
	woff2: 'font',
	ttf: 'font',
	otf: 'font',
	html: 'doc',
	document: 'doc',
	doc: 'doc',
	pdf: 'doc',
	text: 'doc',
	plain: 'doc',
	image: 'img',
	img: 'img',
	png: 'img',
	jpeg: 'img',
	jpg: 'img',
	gif: 'img',
	svg: 'img',
	webp: 'img',
	avif: 'img',
	media: 'media',
	video: 'media',
	audio: 'media',
	mp4: 'media',
	json: 'json',
	xml: 'xml',
	empty: 'other',
	other: 'other',
};

export const shortContentType = ( raw ) => {
	const key = String( raw || 'other' ).toLowerCase();
	if ( CONTENT_TYPE_SHORT[ key ] ) {
		return CONTENT_TYPE_SHORT[ key ];
	}
	const subtype = key.split( '/' ).pop().split( '+' )[ 0 ];
	return CONTENT_TYPE_SHORT[ subtype ] || subtype;
};
