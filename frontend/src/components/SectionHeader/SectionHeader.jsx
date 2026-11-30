import classNames from 'classnames';
import styles from './styles.module.css';

/**
 * Shared section/card header: a section title over an optional subtitle, with
 * optional right-aligned actions (selects, legend, …) passed as children.
 * Replaces the ~14 hand-rolled title/subtitle blocks across the analytics UI.
 *
 * @param {Object} props
 * @param {string} props.title       section title (18px / 600)
 * @param {string} [props.subtitle]  supporting line (16px / 400)
 * @param {Node}   [props.children]  right-aligned actions
 * @param {string} [props.className] extra class on the header row
 * @param {number} [props.level]     heading level of the title (default 2); 3
 *                                   for a section under a dialog's or drawer's
 *                                   own `<h2>`. The look stays the same.
 */
export const SectionHeader = ( {
	title,
	subtitle,
	children,
	className,
	level = 2,
} ) => {
	const Heading = `h${ level }`;
	return (
		<div className={ classNames( styles.header, className ) }>
			<div className={ styles.titleBlock }>
				<Heading className={ styles.title }>{ title }</Heading>
				{ subtitle && (
					<p className={ styles.subtitle }>{ subtitle }</p>
				) }
			</div>
			{ children }
		</div>
	);
};
