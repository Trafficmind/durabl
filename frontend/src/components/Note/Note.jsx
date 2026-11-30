import classNames from 'classnames';
import { __ } from 'lib/i18n';
import {
	CircleAlertIcon,
	CircleCheckIcon,
	CircleInfoIcon,
	TriangleAlertIcon,
	XIcon,
} from 'assets/icons';

import styles from './styles.module.css';

// Figma draws every glyph at a 1.3px line on its 20px box: 1.56 on the
// 24-unit lucide grid, 1.17 on the 18-unit one the check is drawn on.
const LUCIDE_STROKE = 1.56;

const TONES = {
	info: { className: styles.info, Icon: CircleInfoIcon },
	success: {
		className: styles.success,
		Icon: CircleCheckIcon,
		strokeWidth: 1.17,
	},
	caution: { className: styles.caution, Icon: TriangleAlertIcon },
	critical: { className: styles.critical, Icon: CircleAlertIcon },
	neutral: { className: styles.neutral, Icon: CircleInfoIcon },
};

/**
 * A short standing note — the Figma "message" atom (9246:81193): a 20px icon
 * and a line of 15/500 primary text on a tinted block with a 1px border of
 * the same tint, 36px tall, with an optional secondary line under the text and
 * an optional ✕. `info` says what to do to reach something, `success` that a
 * check passed, `caution` what a setting risks or why a check failed,
 * `critical` a state that blocks something, `neutral` a plain remark. A failed
 * read or write is reported by `ErrorBanner`, never by a critical note. As wide
 * as its content unless `fill`; a longer text wraps. Not a live region — it
 * describes what is on screen, it announces nothing.
 *
 * @param {Object}   props
 * @param {string}   [props.tone]            `info` (default) | `success` | `caution` |
 *                                           `critical` | `neutral`
 * @param {Node}     [props.description]     a secondary line under the text (15/400);
 *                                           the icon then sits on the first line
 * @param {Function} [props.icon]            an icon component drawn in place of the
 *                                           tone's glyph, at the same 20px in the
 *                                           tone's colour (the Plans checkout's
 *                                           "Too many attempts" clock, Figma
 *                                           12226:392582)
 * @param {number}   [props.iconStrokeWidth] that icon's stroke width, in its own
 *                                           grid (default the tone's: 1.3px at 20px
 *                                           on lucide's 24px grid)
 * @param {Function} [props.onClose]         draws the ✕ at the end and is called by it
 * @param {boolean}  [props.fill]            span the full width of its container
 * @param {string}   [props.id]              lets a control point at the note (`aria-describedby`)
 * @param {string}   [props.className]       the caller's own class for a local
 *                                           adjustment (such as a margin). It has
 *                                           the same specificity as the note's own
 *                                           classes, so repeat it in the caller's
 *                                           rule (`.custom.custom`).
 * @param {Node}     props.children
 */
export const Note = ( {
	tone = 'info',
	description,
	icon,
	iconStrokeWidth,
	onClose,
	fill = false,
	id,
	className,
	children,
} ) => {
	const {
		className: toneClassName,
		Icon: ToneIcon,
		strokeWidth: toneStrokeWidth = LUCIDE_STROKE,
	} = TONES[ tone ] ?? TONES.info;
	const Icon = icon ?? ToneIcon;
	const strokeWidth = icon
		? iconStrokeWidth ?? LUCIDE_STROKE
		: toneStrokeWidth;
	const hasDescription =
		description !== undefined && description !== null && description !== '';

	return (
		<p
			id={ id }
			className={ classNames(
				styles.note,
				toneClassName,
				fill && styles.fill,
				hasDescription && styles.described,
				className
			) }
		>
			<Icon
				size={ 20 }
				strokeWidth={ strokeWidth }
				className={ styles.icon }
				aria-hidden="true"
			/>
			{ hasDescription ? (
				<span className={ styles.body }>
					<span>{ children }</span>
					<span className={ styles.description }>
						{ description }
					</span>
				</span>
			) : (
				children
			) }
			{ onClose && (
				// Grows into any room the note has, so the ✕ sits at its end
				// and never closer than 16px to the text.
				<span className={ styles.closeSlot }>
					<button
						type="button"
						className={ styles.close }
						aria-label={ __( 'Close' ) }
						onClick={ onClose }
					>
						<XIcon
							size={ 16 }
							strokeWidth={ 2.4 }
							aria-hidden="true"
						/>
					</button>
				</span>
			) }
		</p>
	);
};
