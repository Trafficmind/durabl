import { useId } from '@wordpress/element';
import { __ } from 'lib/i18n';

import { Button } from 'components/Button';

import { featureOffHint } from './featureOffHint';
import styles from './styles.module.css';

/**
 * Why the controls below it do nothing: the installation does not offer this
 * sign-in method at the moment.
 *
 * Laid out as subject glyph, heading, explanation and one primary action,
 * because it says one thing: a screen elsewhere holds a switch this one only
 * reports. It is not an error
 * surface and deliberately not a `caution` one either: nothing failed, nothing
 * stored was lost, and the sentence is what carries the weight.
 *
 * A standing state rather than an event, so it is not a live region; as a named
 * `section` it is a landmark the heading names, which is why the title is not
 * repeated into an `aria-label`.
 *
 * `onManage` is the Settings tab when this screen has one. Where it does not (a
 * subsite of a network, where the tab is the network administrator's, or a
 * single site viewed by an account that is not its administrator), the notice
 * says who can change it instead of offering a button that leads nowhere — see
 * `useManageSettings` and `featureOffHint`. A front-end page says neither: the
 * account holder reading it administers nothing.
 *
 * @param {Object}        props
 * @param {Node}          props.icon       the method's own glyph
 * @param {string}        props.title      the one-line verdict
 * @param {Node}          props.children   what stops working and what is kept
 * @param {Function|null} [props.onManage] opens Login Security → Settings
 */
export const FeatureOffNotice = ( {
	icon,
	title,
	children,
	onManage = null,
} ) => {
	const titleId = `tm-ls-feature-off-${ useId() }`;
	const hint = onManage ? null : featureOffHint();

	return (
		<section className={ styles.notice } aria-labelledby={ titleId }>
			<div className={ styles.row }>
				<div className={ styles.content }>
					<span className={ styles.icon } aria-hidden="true">
						{ icon }
					</span>
					<div>
						<h3 id={ titleId } className={ styles.title }>
							{ title }
						</h3>
						<p className={ styles.description }>{ children }</p>
					</div>
				</div>

				{ /* No frame draws it: the set's m, as the tabs' card actions
				     are. */ }
				{ onManage && (
					<Button size="lg" onClick={ onManage }>
						{ __( 'Manage Login Security settings' ) }
					</Button>
				) }
			</div>

			{ hint && <p className={ styles.hint }>{ hint }</p> }
		</section>
	);
};
