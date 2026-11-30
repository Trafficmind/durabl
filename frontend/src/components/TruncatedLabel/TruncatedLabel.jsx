import {
	createPortal,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import classNames from 'classnames';
import styles from './styles.module.css';

const ANCHOR_GAP = 8;
const CLOSE_DELAY_MS = 150;
// How long the pointer rests on a cut label before its full text opens: a
// pointer swept over a list or a table, or a list scrolled under it, opens
// nothing on the way.
export const OPEN_DELAY_MS = 500;
// Keeps the card off the very edge when it has to be pulled back into view.
const VIEWPORT_MARGIN = 8;
// The element the app renders into: `mountApp` and `mountShadowApp` both give
// it this class, inside the shadow root on a shadow page. The card is drawn
// there, under the page's stylesheet and tokens.
const APP_ROOT = '.tmRoot';

/**
 * Single-line text that truncates with an ellipsis and reveals the full value
 * in a hover tooltip — but only when it's actually cropped. Shadow-DOM safe
 * (matches the shared ChartTooltip style, no coloured dot). A `note` is a
 * line of the card in a heavier weight, opened with it whether the text is
 * cut or not: above the full value when the label cuts it, alone when it
 * does not. The card is hidden from assistive technology, so a caller
 * describes the control with the note itself (`aria-describedby`).
 *
 * The tooltip is `position: fixed` and drawn through a portal into the app's
 * root element (`.tmRoot`, inside the shadow root on a shadow page), so no
 * `overflow: hidden` ancestor clips it, no stacking context of the caller
 * covers it, and no selector of the caller's (`span`, `:last-child`, …)
 * reaches it. Outside an app root it is drawn after the label instead. It is
 * hidden from assistive technology: the label already holds the whole text.
 * By default the card tracks the cursor and ignores pointer events;
 * `interactive` opens it anchored under the label and keeps it while the
 * pointer is over the label or the card, so its text can be selected; a press
 * or click on that card does not bubble to a clickable row around it (Tools →
 * Settings' setting rows). Either way the card opens only once the pointer has
 * rested on the label for `openDelay`, and a press on the label closes it
 * until the pointer leaves: the press opens a menu, sorts a column or follows
 * a link, and the card would cover what it opens. While the card is open the
 * label carries `data-truncated-open`, for a row that keeps its hover look
 * while the pointer is on the card.
 *
 * Whether the text is cut is read off this element alone (`scrollWidth` past
 * `clientWidth`), so it must be the box that clips: an auto-width label inside
 * a cell that clips instead never reports a cut and never opens its card. By
 * default the label is a content-sized inline block capped at 240px. `bare`
 * drops that sizing and keeps only the ellipsis, for a label whose `className`
 * already lays it out (a flex track, a block filling its cell) — the caller's
 * class then owns display and width, with nothing of this module's to outrank.
 *
 * @param {Object}  props
 * @param {Node}    props.text               the full label text (a node is drawn
 *                                           as is, in the label and in the card).
 * @param {Node}    [props.note]             a line of the card shown on hover even
 *                                           when the text fits (what a control does,
 *                                           why it is disabled).
 * @param {string}  [props.className]        extra class for the visible label.
 * @param {string}  [props.tooltipClassName] extra class for the tooltip card
 *                                           (e.g. a wider max-width for file paths).
 * @param {boolean} [props.bare]             keep only the ellipsis; `className`
 *                                           sizes the label (default false).
 * @param {string}  [props.as]               the label's element (default `span`):
 *                                           `h3`, `label`, `div`, … where the text
 *                                           is that element.
 * @param {boolean} [props.interactive]      anchor the card and let it be hovered
 *                                           and selected (default false).
 * @param {number}  [props.offsetX]          cursor-mode horizontal offset in px
 *                                           (default 12; negative opens to the left).
 * @param {number}  [props.offsetY]          cursor-mode vertical offset in px (default 16).
 * @param {number}  [props.openDelay]        ms the pointer stays on the label before
 *                                           the card opens (default `OPEN_DELAY_MS`;
 *                                           0 opens it at once).
 * @param {Object}  [props.rest]             any other attribute (`id`, `htmlFor`,
 *                                           `aria-*`) goes to the label element.
 */
export const TruncatedLabel = ( {
	text,
	note,
	className,
	tooltipClassName,
	bare = false,
	as: Tag = 'span',
	interactive = false,
	offsetX = 12,
	offsetY = 16,
	openDelay = OPEN_DELAY_MS,
	...rest
} ) => {
	const labelRef = useRef( null );
	const cardRef = useRef( null );
	const closeTimer = useRef( null );
	const openTimer = useRef( null );
	// Cursor mode: where the pointer is, for a card opening after a delay.
	const pointer = useRef( null );
	// A press on the label keeps the card shut until the pointer leaves it.
	const pressed = useRef( false );
	// `tip` is where the card would like to sit; `pos` is where it fits, for
	// the `tip` it was measured for. The correction needs the card's real
	// size, so it runs after it renders.
	const [ tip, setTip ] = useState( null );
	const [ pos, setPos ] = useState( null );

	const cancelClose = () => {
		if ( closeTimer.current ) {
			window.clearTimeout( closeTimer.current );
			closeTimer.current = null;
		}
	};

	const cancelOpen = () => {
		if ( openTimer.current ) {
			window.clearTimeout( openTimer.current );
			openTimer.current = null;
		}
	};

	useEffect(
		() => () => {
			cancelClose();
			cancelOpen();
		},
		[]
	);

	// An anchored card stays where it opened: once the page, or a list under
	// it, scrolls, it no longer sits under its label, so it closes.
	useEffect( () => {
		if ( ! interactive || ! tip ) {
			return undefined;
		}
		const close = () => {
			cancelClose();
			setTip( null );
		};
		const options = { capture: true, passive: true };
		window.addEventListener( 'scroll', close, options );
		return () => window.removeEventListener( 'scroll', close, options );
	}, [ interactive, tip ] );

	// Pull the card back inside the viewport: `position: fixed` means a label
	// near the right edge (or the bottom row of a long table) would otherwise
	// have its tooltip cropped by the window. Measured in a layout effect, so
	// the correction lands before the browser paints — no visible jump.
	useLayoutEffect( () => {
		if ( ! tip || ! cardRef.current ) {
			return;
		}

		const card = cardRef.current;
		const {
			width,
			height,
			left: shownLeft,
			top: shownTop,
		} = card.getBoundingClientRect();
		// `top`/`left` resolve against the card's containing block: the
		// viewport, unless an ancestor contains fixed boxes (a `transform`, a
		// `filter`, `contain: layout`). Where the card shows minus where it was
		// put is that block's origin, taken off the viewport position below —
		// zero in the ordinary case.
		const originX = shownLeft - ( parseFloat( card.style.left ) || 0 );
		const originY = shownTop - ( parseFloat( card.style.top ) || 0 );
		const left = Math.max(
			VIEWPORT_MARGIN,
			Math.min( tip.left, window.innerWidth - width - VIEWPORT_MARGIN )
		);
		// No room below: flip the card above the cursor/label instead of
		// letting it run off the bottom.
		const overflowsBottom =
			tip.top + height > window.innerHeight - VIEWPORT_MARGIN;
		const top = overflowsBottom
			? Math.max( VIEWPORT_MARGIN, tip.top - height - ANCHOR_GAP * 2 )
			: tip.top;

		setPos( { tip, top: top - originY, left: left - originX } );
	}, [ tip ] );

	const isCropped = () => {
		const el = labelRef.current;
		return Boolean( el && el.scrollWidth > el.clientWidth );
	};

	// Whether there is a card to show: the cut text, or a note.
	const hasCard = () => Boolean( note ) || isCropped();

	const placeAtCursor = () => {
		const { x, y } = pointer.current;
		const cut = isCropped();
		setTip(
			cut || note ? { top: y + offsetY, left: x + offsetX, cut } : null
		);
	};

	// Cursor mode: the card opens `openDelay` after the pointer reaches the
	// label, where the pointer is by then, and follows it from there. A move
	// over the label arms it too, for a pointer a scroll left resting on a
	// label it never entered.
	const followCursor = ( e ) => {
		pointer.current = { x: e.clientX, y: e.clientY };
		if ( pressed.current ) {
			return;
		}
		if ( tip || ! openDelay ) {
			placeAtCursor();
			return;
		}
		if ( openTimer.current || ! hasCard() ) {
			return;
		}
		openTimer.current = window.setTimeout( () => {
			openTimer.current = null;
			placeAtCursor();
		}, openDelay );
	};

	const anchorUnderLabel = () => {
		cancelClose();
		const cut = isCropped();
		if ( ! cut && ! note ) {
			setTip( null );
			return;
		}
		const rect = labelRef.current.getBoundingClientRect();
		setTip( { top: rect.bottom + ANCHOR_GAP, left: rect.left, cut } );
	};

	// Interactive: the card opens `openDelay` after the pointer reaches the
	// label, and not at all if it moves on first. A move over the label arms it
	// too, for a pointer a scroll left resting on a label it never entered.
	// A label that is not cut, and has no note, arms nothing.
	const openSoon = () => {
		cancelClose();
		if ( pressed.current ) {
			return;
		}
		if ( ! openDelay ) {
			anchorUnderLabel();
			return;
		}
		if ( tip || openTimer.current || ! hasCard() ) {
			return;
		}
		openTimer.current = window.setTimeout( () => {
			openTimer.current = null;
			anchorUnderLabel();
		}, openDelay );
	};

	const closeSoon = () => {
		cancelClose();
		closeTimer.current = window.setTimeout(
			() => setTip( null ),
			CLOSE_DELAY_MS
		);
	};

	// A press acts on the label (opens a select's menu, sorts a column,
	// follows a link): the card closes and stays shut until the pointer leaves.
	const closeOnPress = () => {
		pressed.current = true;
		cancelOpen();
		cancelClose();
		setTip( null );
	};

	const labelHandlers = interactive
		? {
				onMouseEnter: openSoon,
				onMouseMove: openDelay ? openSoon : undefined,
				onMouseDown: closeOnPress,
				onMouseLeave: () => {
					pressed.current = false;
					cancelOpen();
					closeSoon();
				},
		  }
		: {
				onMouseEnter: followCursor,
				onMouseMove: followCursor,
				onMouseDown: closeOnPress,
				onMouseLeave: () => {
					pressed.current = false;
					cancelOpen();
					setTip( null );
				},
		  };

	// The interactive card is for reading and selecting its text: a press or a
	// click on it stays its own, never reaching a clickable row it sits in.
	const keepToCard = ( event ) => event.stopPropagation();

	const cardHandlers = interactive
		? {
				onMouseEnter: cancelClose,
				onMouseLeave: closeSoon,
				onMouseDown: keepToCard,
				onClick: keepToCard,
		  }
		: {};

	// Where the card fits once measured; where it would like to sit before.
	const place = pos && pos.tip === tip ? pos : tip;

	// A note-only card has nothing left to show once its note is taken away.
	const card = tip && ( tip.cut || note ) && (
		<span
			ref={ cardRef }
			aria-hidden="true"
			className={ classNames(
				styles.tooltip,
				interactive && styles.tooltipInteractive,
				tooltipClassName
			) }
			style={ { top: place.top, left: place.left } }
			{ ...cardHandlers }
		>
			{ note && (
				<span
					className={ classNames(
						styles.note,
						tip.cut && styles.noteAbove
					) }
				>
					{ note }
				</span>
			) }
			{ tip.cut && text }
		</span>
	);
	// Read only once the card is open, which a pointer on the mounted label does.
	const appRoot = card ? labelRef.current?.closest( APP_ROOT ) : null;

	return (
		<>
			<Tag
				{ ...rest }
				ref={ labelRef }
				className={ classNames(
					bare ? styles.bare : styles.label,
					className
				) }
				data-truncated-open={ card ? 'true' : undefined }
				{ ...labelHandlers }
			>
				{ text }
			</Tag>
			{ appRoot ? createPortal( card, appRoot ) : card }
		</>
	);
};
