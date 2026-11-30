import styles from '../../../scan.module.css';

/**
 * A single scan-stage icon: the 40px silver circle with the stage's glyph in
 * white (Figma 9727:111746). The stage's state is the badge beside it, not the
 * icon.
 * @param {Object}   props
 * @param {Function} props.Icon            icon component (from assets/icons)
 * @param {string}   [props.iconClassName] a class for the glyph (an optical nudge)
 */
export const ScanStageIcon = ( { Icon, iconClassName } ) => (
	<span className={ styles.stageIconBadge }>
		{ Icon && <Icon className={ iconClassName } /> }
	</span>
);
