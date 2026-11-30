import classNames from 'classnames';
import { ChevronRightIcon } from 'assets/icons';
import { Button } from 'components/Button';
import styles from './styles.module.css';

/**
 * A Dashboard card's footer link ("View all ›", "Manage WAF rules ›"): a rule,
 * then the link across the card. The whole row is the link and fills on hover
 * out to the card's edges, as the Crawl Control card's rows do.
 *
 * @param {Object}  props
 * @param {string}  props.href         where the link leads
 * @param {Node}    props.children     the link's label
 * @param {boolean} [props.ruled=true] draw the rule above the row; off where
 *                                     the line above is already drawn (the
 *                                     last table row's separator)
 */
export const CardFooterLink = ( { href, children, ruled = true } ) => (
	<div
		className={ classNames(
			styles.footer,
			ruled ? styles.ruled : styles.unruled
		) }
	>
		<div className={ styles.row }>
			<Button
				variant="mutedLink"
				href={ href }
				fullWidth
				className={ styles.link }
				trailingIcon={ <ChevronRightIcon aria-hidden="true" /> }
			>
				{ children }
			</Button>
		</div>
	</div>
);
