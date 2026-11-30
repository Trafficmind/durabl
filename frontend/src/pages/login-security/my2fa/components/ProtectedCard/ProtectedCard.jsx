import { __, _n, sprintf } from 'lib/i18n';
import { PageCard } from 'components/PageCard';
import { Button } from 'components/Button';
import ErrorBanner from 'components/ErrorBanner';
import {
	FingerprintIcon,
	KeyRoundLucideIcon,
	MailIcon,
	ShieldBanIcon,
	SmartphoneIcon,
} from 'assets/icons';
import { METHOD } from '../../../twoFactorMethods';
import { twoFactorActionDisabled } from '../../featureState';
import { IconTile } from 'components/IconTile';
import head from '../../cardHead.module.css';
import styles from './styles.module.css';

/**
 * What the tab shows while 2FA is on (Figma 11495:321689): the method, the backup
 * codes and the way out — and, once the account's email has moved away from where
 * codes go, the way to follow it. Its rows sit on faint lines, each with a 40px icon
 * tile; the way out is the one red button.
 *
 * While the installation offers no 2FA the card stays, because the factor does: only
 * the two writes the routes refuse go inert, and never "Disable 2FA" — see
 * `featureState.js`.
 *
 * @param {Object}    props
 * @param {string}    props.method               `totp` | `email`
 * @param {number}    props.remaining            unused backup codes
 * @param {boolean}   [props.featureEnabled]     whether the installation asks for a second factor
 * @param {boolean}   [props.roleWithdrawn]      the account's roles withdraw 2FA, which
 *                                               closes changing the method or its address
 * @param {string}    [props.emailAddress]       where codes go
 * @param {boolean}   [props.emailMismatch]      the account's email differs from it
 * @param {string}    [props.accountEmail]       the account's own email
 * @param {Function}  props.onChangeMethod
 * @param {Function}  props.onMoveAddress
 * @param {Function}  props.onManageCodes
 * @param {Function}  props.onDisable
 * @param {?Function} [props.onAddPasskey]       opens the Add passkey dialog; null leaves
 *                                               the row out
 * @param {boolean}   [props.addPasskeyDisabled] the dialog would be refused (browser,
 *                                               limit)
 */
export const ProtectedCard = ( {
	method,
	remaining,
	featureEnabled = true,
	roleWithdrawn = false,
	emailAddress = '',
	emailMismatch = false,
	accountEmail = '',
	onChangeMethod,
	onMoveAddress,
	onManageCodes,
	onDisable,
	onAddPasskey = null,
	addPasskeyDisabled = false,
} ) => {
	const email = METHOD.EMAIL === method;

	const addressRow = emailMismatch
		? [
				{
					key: 'address',
					icon: <MailIcon size={ 20 } />,
					title: __( 'Code address' ),
					description: sprintf(
						/* translators: %s: the account's new email address */
						__( 'Send your codes to %s' ),
						accountEmail
					),
					action: __( 'Update address' ),
					onClick: onMoveAddress,
				},
		  ]
		: [];

	const rows = [
		{
			key: 'method',
			icon: email ? (
				<MailIcon size={ 20 } />
			) : (
				<SmartphoneIcon size={ 20 } />
			),
			title: __( 'Verification method' ),
			description: email ? __( 'Email' ) : __( 'Authenticator app' ),
			action: __( 'Change method' ),
			onClick: onChangeMethod,
		},
		...addressRow,
		{
			key: 'codes',
			icon: <KeyRoundLucideIcon size={ 20 } />,
			title: __( 'Recovery codes' ),
			description: sprintf(
				/* translators: %d: number of unused recovery codes */
				_n( '%d code remaining', '%d codes remaining', remaining ),
				remaining
			),
			action: __( 'Manage codes' ),
			onClick: onManageCodes,
		},
		...( onAddPasskey
			? [
					{
						key: 'passkey',
						icon: <FingerprintIcon size={ 20 } />,
						title: __( 'Add a passkey' ),
						description: __(
							'Authenticate with biometrics or a device screen lock'
						),
						action: __( 'Add passkey' ),
						onClick: onAddPasskey,
						disabled: addPasskeyDisabled,
					},
			  ]
			: [] ),
		{
			key: 'disable',
			icon: <ShieldBanIcon size={ 20 } />,
			title: __( 'Disable 2FA' ),
			description: __( 'Turn off sign-in verification' ),
			action: __( 'Disable 2FA' ),
			danger: true,
			onClick: onDisable,
		},
	];

	return (
		<PageCard
			basis="100%"
			rounded
			title={ __( 'Your account is protected' ) }
			titleClassName={ head.title }
			subtitleClassName={ head.subtitle }
			contentClassName={ styles.content }
			subtitle={
				email
					? __( 'Use a code sent to your email when you sign in' )
					: __(
							'Use a code from your authenticator app when you sign in'
					  )
			}
		>
			{ emailMismatch && (
				<ErrorBanner
					variant="warning"
					flush
					message={ sprintf(
						/* translators: %s: email address codes are sent to */
						__(
							'Your account email address has changed. Verification codes are still sent to %s until you update the address.'
						),
						emailAddress
					) }
				/>
			) }
			{ /* The rows' own box, so the last of them is `:last-child` whether
			     the address warning is drawn above or not. */ }
			<div>
				{ rows.map( ( row ) => (
					<div key={ row.key } className={ styles.row }>
						<IconTile size="sm">{ row.icon }</IconTile>
						<div className={ styles.rowText }>
							<span className={ styles.rowTitle }>
								{ row.title }
							</span>
							<span className={ styles.rowDescription }>
								{ row.description }
							</span>
						</div>
						<Button
							variant={ row.danger ? 'danger' : 'neutral' }
							size="lg"
							disabled={
								row.disabled ||
								twoFactorActionDisabled(
									row.key,
									featureEnabled,
									roleWithdrawn
								)
							}
							onClick={ row.onClick }
						>
							{ row.action }
						</Button>
					</div>
				) ) }
			</div>
		</PageCard>
	);
};
