import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import {
	blockTagOf,
	safeUrl,
	sanitizeMessage,
	unwrapNestedBlocks,
} from '../../../../lib/lockoutMessage';

/**
 * Business hook for the message editor: a `contentEditable` box driven by the
 * browser's own editing commands, and an HTML view of the same value.
 *
 * The box is not a controlled element — React writing `innerHTML` on every
 * keystroke would throw the caret to the start — so the value is written into
 * it only when it differs from what the box already holds (a load, a switch
 * back from HTML, a reset), and every edit is read back out of it.
 *
 * @param {Object}   props
 * @param {string}   props.value    the message HTML
 * @param {Function} props.onChange `( html ) => void`
 * @param {boolean}  props.disabled no editing (the message has not loaded)
 */
export const useMessageEditor = ( { value, onChange, disabled } ) => {
	const [ mode, setMode ] = useState( 'visual' );
	const [ blockTag, setBlockTag ] = useState( 'p' );
	const editorRef = useRef( null );
	// The selection inside the box, kept while a toolbar control has focus.
	const rangeRef = useRef( null );

	useEffect( () => {
		const editor = editorRef.current;
		if ( editor && 'visual' === mode && editor.innerHTML !== value ) {
			// Never the stored text as it is: it may come from another
			// administrator, an import, or the HTML view.
			editor.innerHTML = sanitizeMessage( value );
		}
	}, [ value, mode ] );

	useEffect( () => {
		const ownerDocument = editorRef.current?.ownerDocument ?? document;
		const handleSelection = () => {
			const editor = editorRef.current;
			const selection = ownerDocument.getSelection();
			if (
				! editor ||
				! selection?.rangeCount ||
				! editor.contains( selection.anchorNode )
			) {
				return;
			}
			rangeRef.current = selection.getRangeAt( 0 ).cloneRange();
			setBlockTag(
				blockTagOf( ownerDocument.queryCommandValue( 'formatBlock' ) )
			);
		};
		ownerDocument.addEventListener( 'selectionchange', handleSelection );
		return () =>
			ownerDocument.removeEventListener(
				'selectionchange',
				handleSelection
			);
	}, [] );

	const readBack = () => onChange( editorRef.current?.innerHTML ?? '' );

	const run = ( command, argument ) => {
		const editor = editorRef.current;
		if ( disabled || ! editor ) {
			return;
		}
		const selection = editor.ownerDocument.getSelection();
		const inside =
			selection?.rangeCount && editor.contains( selection.anchorNode );
		editor.focus();
		// Put back the selection a menu or a prompt took away; one still in
		// the box is newer than the copy kept here.
		if ( ! inside && rangeRef.current && selection ) {
			selection.removeAllRanges();
			selection.addRange( rangeRef.current );
		}
		// Enter starts a paragraph rather than Chrome's default `<div>`.
		editor.ownerDocument.execCommand(
			'defaultParagraphSeparator',
			false,
			'p'
		);
		editor.ownerDocument.execCommand( command, false, argument );
		unwrapNestedBlocks( editor );
		readBack();
	};

	// A toolbar button must not take focus, or the selection it acts on goes.
	const keepSelection = ( event ) => event.preventDefault();

	const askUrl = ( question, allowEmail ) => {
		// eslint-disable-next-line no-alert -- the editor is deliberately light
		const typed = window.prompt( question, 'https://' );
		if ( null === typed ) {
			return null;
		}
		return safeUrl( typed, allowEmail );
	};

	return {
		mode,
		setMode,
		editorRef,
		blockTag,
		keepSelection,
		handleInput: readBack,
		// Pasted text arrives plain, so another page's styles stay out.
		handlePaste: ( event ) => {
			event.preventDefault();
			run( 'insertText', event.clipboardData.getData( 'text/plain' ) );
		},
		handleHtmlChange: ( event ) => onChange( event.target.value ),
		setBlock: ( tag ) => {
			setBlockTag( tag );
			run( 'formatBlock', `<${ tag }>` );
		},
		bold: () => run( 'bold' ),
		italic: () => run( 'italic' ),
		bulletList: () => run( 'insertUnorderedList' ),
		numberedList: () => run( 'insertOrderedList' ),
		quote: () => run( 'formatBlock', '<blockquote>' ),
		alignLeft: () => run( 'justifyLeft' ),
		alignCenter: () => run( 'justifyCenter' ),
		link: () => {
			const url = askUrl( __( 'Link address' ), true );
			if ( ! url ) {
				return;
			}
			// With nothing selected there is no text to link: the address is it.
			const live = editorRef.current.ownerDocument.getSelection();
			const collapsed =
				live?.rangeCount &&
				editorRef.current.contains( live.anchorNode )
					? live.isCollapsed
					: rangeRef.current?.collapsed ?? true;
			if ( collapsed ) {
				const anchor =
					editorRef.current.ownerDocument.createElement( 'a' );
				anchor.href = url;
				anchor.textContent = url;
				run( 'insertHTML', anchor.outerHTML );
			} else {
				run( 'createLink', url );
			}
		},
		image: () => {
			const url = askUrl( __( 'Image address' ), false );
			if ( url ) {
				run( 'insertImage', url );
			}
		},
	};
};
