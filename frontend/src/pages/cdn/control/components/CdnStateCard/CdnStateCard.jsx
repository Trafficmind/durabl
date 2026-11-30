import classNames from 'classnames';

import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';

const TONE_CLASS = {
	accent: styles.accent,
	caution: styles.caution,
	critical: styles.critical,
};

/**
 * A state the CDN Control tab cannot work past — no Trafficmind account, no
 * storage yet — said once, above the cards it explains: the round tinted icon
 * the Vulnerability Scanner's Progress tiles use, a title, one sentence and
 * the one control that clears it.
 *
 * @param {Object} props
 * @param {Node}   props.icon     the state's glyph, 28px
 * @param {string} props.title    what is wrong, as a heading
 * @param {string} props.text     what to do about it
 * @param {string} [props.tone]   `accent` (default) | `caution` | `critical`
 * @param {Node}   [props.action] the control that clears the state
 */
export const CdnStateCard = ( {
	icon,
	title,
	text,
	tone = 'accent',
	action,
} ) => (
	<PageCard contentClassName={ styles.row }>
		<span
			className={ classNames(
				styles.icon,
				TONE_CLASS[ tone ] ?? styles.accent
			) }
			aria-hidden="true"
		>
			{ icon }
		</span>
		<div className={ styles.body }>
			<h3 className={ styles.title }>{ title }</h3>
			<p className={ styles.text }>{ text }</p>
		</div>
		{ action && <div className={ styles.action }>{ action }</div> }
	</PageCard>
);
