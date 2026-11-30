import { __, sprintf } from 'lib/i18n';
import { ChevronDownIcon, DurablIcon } from 'assets/icons';
import { ConfirmModal } from 'components/ConfirmModal';
import { Dropdown } from 'components/Dropdown';
import { useQuickActionsMenu } from './hooks/useQuickActionsMenu';
import { ResetPasswordsOptions } from './ResetPasswordsOptions';
import styles from './styles.module.css';

// One whole sentence per action, looked up rather than chosen by a ternary (i18n rule).
const CONFIRM_TITLE = {
	log_out_everyone: __( 'Sign out all users?' ),
	reset_passwords: __( 'Reset passwords?' ),
	reinstall_plugins: __( 'Reinstall plugins?' ),
	reinstall_core: __( 'Reinstall WordPress core?' ),
	run_scan: __( 'Run a security scan?' ),
	purge_edge_cache: __( 'Purge edge cache?' ),
	download_diagnostics: __( 'Download diagnostics?' ),
};

const CONFIRM_TEXT = {
	log_out_everyone: __(
		'Everyone who can access wp-admin will be signed out except you. Store customers remain signed in.'
	),
	reset_passwords: __(
		'Accounts with the chosen roles, except yours, will be signed out and must set a new password before signing in again. Their passkeys, application passwords and WooCommerce API keys are removed. Shop customers are not affected.'
	),
	reinstall_plugins: sprintf(
		/* translators: 1: the WordPress.org plugin directory host. */
		__(
			'Every plugin from %1$s is replaced with a clean copy of the same version. Settings and active plugins are kept. Files a plugin added to its own folder are removed. Plugins not available on %1$s are skipped. This can take a few minutes.'
		),
		'wordpress.org'
	),
	reinstall_core: __(
		'The WordPress core files are replaced with a clean copy of the same version and language. Themes, plugins, uploads, settings and wp-config.php are kept. The site shows a maintenance notice for a moment while the files are copied.'
	),
	run_scan: __(
		'Scan WordPress core, plugins, themes and settings now. Track progress in Vulnerability Scanner.'
	),
	purge_edge_cache: __(
		'Remove cached content for this domain from the Trafficmind edge. Visitors will receive fresh content from your site until the cache fills again.'
	),
	download_diagnostics: __(
		'Save a diagnostic report about Durabl and this server for support. Passwords, keys, email addresses and visitor data are excluded.'
	),
};

const CONFIRM_LABEL = {
	log_out_everyone: __( 'Log out everyone' ),
	reset_passwords: __( 'Reset passwords' ),
	reinstall_plugins: __( 'Reinstall plugins' ),
	reinstall_core: __( 'Reinstall WordPress' ),
	run_scan: __( 'Run scan' ),
	purge_edge_cache: __( 'Purge cache' ),
	download_diagnostics: __( 'Download' ),
};

/**
 * The page header's Quick actions menu (Figma 9738:114237): the page's actions in a
 * dropdown, each confirmed before it runs. Shown only on a screen that manages the
 * installation.
 *
 * @param {Object}   props
 * @param {string[]} props.actions The page's action keys, in menu order.
 */
export const QuickActionsMenu = ( { actions: keys } ) => {
	const {
		visible,
		actions,
		pendingAction,
		pendingIsDestructive,
		running,
		confirmDisabled,
		resetOptions,
		handleAction,
		handleCancel,
		handleConfirm,
	} = useQuickActionsMenu( keys );

	if ( ! visible ) {
		return null;
	}

	return (
		<>
			<Dropdown
				menuClassName={ styles.menu }
				trigger={ ( open ) => (
					<button
						type="button"
						className={ styles.trigger }
						aria-haspopup="menu"
						aria-expanded={ open }
					>
						<DurablIcon
							size={ 20 }
							className={ styles.logo }
							aria-hidden="true"
						/>
						<span>{ __( 'Quick actions' ) }</span>
						<ChevronDownIcon
							size={ 16 }
							strokeWidth={ 1.95 }
							aria-hidden="true"
						/>
					</button>
				) }
			>
				{ ( close ) => (
					<div role="menu" className={ styles.list }>
						{ actions.map( ( { key, Icon, label, soon } ) => (
							<button
								key={ key }
								type="button"
								role="menuitem"
								className={ styles.item }
								disabled={ soon }
								onClick={ () => {
									close();
									handleAction( key );
								} }
							>
								<Icon
									size={ 20 }
									width={ 20 }
									height={ 20 }
									strokeWidth={ 1.56 }
									className={ styles.icon }
									aria-hidden="true"
								/>
								{ label }
								{ soon && (
									<span className={ styles.soon }>
										{ __( 'Soon' ) }
									</span>
								) }
							</button>
						) ) }
					</div>
				) }
			</Dropdown>
			{ pendingAction && (
				<ConfirmModal
					open
					title={ CONFIRM_TITLE[ pendingAction ] }
					confirmLabel={ CONFIRM_LABEL[ pendingAction ] }
					confirmVariant={
						pendingIsDestructive ? 'danger' : 'primary'
					}
					confirmIcon={ null }
					confirmDisabled={ confirmDisabled }
					busy={ running }
					onConfirm={ handleConfirm }
					onCancel={ handleCancel }
				>
					{ CONFIRM_TEXT[ pendingAction ] }
					{ resetOptions && (
						<ResetPasswordsOptions { ...resetOptions } />
					) }
				</ConfirmModal>
			) }
		</>
	);
};
