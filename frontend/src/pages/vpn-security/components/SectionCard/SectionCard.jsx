import classNames from 'classnames';
import styles from './styles.module.css';

/**
 * The page's card: a 22px title over a 16px subtitle, and the section body
 * below. `divided` is the how-to's header: an 18px title over a secondary
 * subtitle, ruled off from the body.
 *
 * Local rather than `PageCard`, which is drawn to the earlier card spec (12px
 * radius, 18px title, a divider under the header) — this page is drawn in the
 * newer one, and overriding every one of those from outside would depend on
 * stylesheet order inside the shadow root.
 *
 * @param {Object}  props
 * @param {string}  props.title
 * @param {string}  props.subtitle
 * @param {boolean} [props.divided]       the ruled-off 18px header
 * @param {string}  [props.bodyClassName] layout of the body (grid, row, …)
 * @param {Node}    props.children
 */
export const SectionCard = ( {
	title,
	subtitle,
	divided = false,
	bodyClassName,
	children,
} ) => (
	<section className={ classNames( styles.card, divided && styles.divided ) }>
		<header className={ styles.head }>
			<div className={ styles.titles }>
				<h2 className={ styles.title }>{ title }</h2>
				<p className={ styles.subtitle }>{ subtitle }</p>
			</div>
		</header>
		<div className={ classNames( styles.body, bodyClassName ) }>
			{ children }
		</div>
	</section>
);
