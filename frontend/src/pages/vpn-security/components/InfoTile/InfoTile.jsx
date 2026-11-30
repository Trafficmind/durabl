import classNames from 'classnames';
import styles from './styles.module.css';

/**
 * A bordered tile: a mark over a 16px title and a 16px secondary line
 * ("Why use ApexGuard", "Security and trust").
 *
 * @param {Object}  props
 * @param {Node}    props.media       the mark — a glyph disc or a badge
 * @param {string}  props.title
 * @param {string}  props.text
 * @param {boolean} [props.highlight] accent-tinted, spanning two columns
 */
export const InfoTile = ( { media, title, text, highlight = false } ) => (
	<div className={ classNames( styles.tile, highlight && styles.highlight ) }>
		{ media }
		<div className={ styles.text }>
			<h3 className={ styles.title }>{ title }</h3>
			<p className={ styles.line }>{ text }</p>
		</div>
	</div>
);
