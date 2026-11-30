import { __ } from 'lib/i18n';
import { Checkbox } from 'components/Checkbox';
import { DataUnavailable } from 'components/DataUnavailable';
import styles from './styles.module.css';

/**
 * Reset passwords' choices inside its confirmation: which admin roles it covers and
 * whether each account is emailed a link.
 *
 * @param {Object}   props
 * @param {Array}    props.choices      `[{ role, name }]`
 * @param {string[]} props.selected     Chosen role names.
 * @param {boolean}  props.loading
 * @param {boolean}  props.unavailable  The roles could not be read.
 * @param {boolean}  props.notify
 * @param {Function} props.toggleRole
 * @param {Function} props.toggleNotify
 */
export const ResetPasswordsOptions = ( {
	choices,
	selected,
	loading,
	unavailable,
	notify,
	toggleRole,
	toggleNotify,
} ) => (
	<div className={ styles.resetOptions }>
		<fieldset className={ styles.roles }>
			<legend className={ styles.rolesLegend }>{ __( 'Roles' ) }</legend>
			{ loading && <p>{ __( 'Loading…' ) }</p> }
			{ unavailable && <DataUnavailable /> }
			{ choices.map( ( { role, name } ) => (
				<div key={ role } className={ styles.option }>
					<Checkbox
						id={ `durabl-reset-role-${ role }` }
						checked={ selected.includes( role ) }
						onChange={ () => toggleRole( role ) }
					/>
					<label htmlFor={ `durabl-reset-role-${ role }` }>
						{ name }
					</label>
				</div>
			) ) }
		</fieldset>
		<div className={ styles.option }>
			<Checkbox
				id="durabl-reset-notify"
				checked={ notify }
				onChange={ toggleNotify }
			/>
			<label htmlFor="durabl-reset-notify">
				{ __( 'Email each account a link to set a new password' ) }
			</label>
		</div>
	</div>
);
