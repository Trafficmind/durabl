import {
	KeyRoundIcon,
	KeyRoundLucideIcon,
	LaptopMinimalIcon,
	PencilLucideIcon,
	PlusLucideIcon,
	SmartphoneIcon,
	Trash2Icon,
} from 'assets/icons';
import { Button } from 'components/Button';
import { NoData } from 'components/NoData';
import { PageCard } from 'components/PageCard';
import { RowActionsMenu } from 'components/RowActionsMenu';
import { __, sprintf } from 'lib/i18n';

import { AddPasskeyDialog } from '../../../components/AddPasskeyDialog';
import { RemovePasskeyDialog } from '../RemovePasskeyDialog';
import { RenamePasskeyDialog } from '../RenamePasskeyDialog';
import { usePasskeyList } from './hooks/usePasskeyList';

import { IconTile } from 'components/IconTile';
import styles from './styles.module.css';

// `passkeyListEmptyKey()` → the empty list's sentence.
// The designed empty state's height, which the loading box keeps.
const EMPTY_HEIGHT = 196;

const EMPTY_LABEL = {
	loading: __( 'Loading…' ),
	empty: __( 'No passkeys are registered for your account yet' ),
	withdrawn: __( 'Passkeys are not available for your account' ),
};

// What the card's subtitle says, by whether the account's roles offer passkeys.
const SUBTITLE = {
	offered: __(
		'Sign in using a fingerprint, face recognition or device PIN'
	),
	withdrawn: __(
		'Your role cannot add passkeys. Passkeys already on file keep working and can be removed.'
	),
};

// `passkeyDeviceKind()` → the row's glyph. All three on lucide's 24px grid, so
// `IconTile` `sm` draws them at 20px with one stroke (the 2FA card's key too).
const DEVICE_ICONS = {
	phone: SmartphoneIcon,
	device: LaptopMinimalIcon,
	key: KeyRoundLucideIcon,
};

/**
 * The account's registered passkeys (Figma 11525:326551), and the three dialogs
 * that act on them: a list under the header's line, each row a 40px tile with the
 * device glyph, the name over "Added … · Last used …", and the ⋮ menu.
 *
 * A failed read shows "Data unavailable" rather than this card's own empty copy:
 * "No passkeys yet" is a claim about an account nothing could read, and it is the
 * one sentence that would make a person register a second credential they already
 * have.
 *
 * "Add passkey" is `persistentActions` rather than `actions`: it opens a dialog and
 * acts on nothing in the list, so a failed read must not take away the one control
 * that would give the card something to show. It is left out entirely while the
 * account's roles withdraw passkeys — the rows keep rename and remove, and a viewer who
 * may change that is offered the settings instead while nothing is on file — and it is
 * replaced by the reason on a front-end page whose host cannot run a ceremony.
 */
export const PasskeyList = () => {
	const {
		rows,
		isLoading,
		isError,
		emptyKey,
		subtitleKey,
		showAdd,
		addNotice,
		addDisabled,
		onManageSettings,
		adding,
		renaming,
		removing,
		openAdd,
		openRename,
		openRemove,
		closeDialog,
	} = usePasskeyList();

	return (
		<PageCard
			rounded
			title={ __( 'Your passkeys' ) }
			titleClassName={ styles.title }
			subtitle={ SUBTITLE[ subtitleKey ] }
			subtitleClassName={ styles.subtitle }
			persistentActions={
				( showAdd && (
					<Button
						variant="primary"
						size="lg"
						disabled={ addDisabled }
						onClick={ openAdd }
						icon={ <PlusLucideIcon /> }
					>
						{ __( 'Add passkey' ) }
					</Button>
				) ) ||
				( addNotice && (
					<p className={ styles.addNotice }>{ addNotice }</p>
				) ) ||
				// No frame draws it: the set's m, as "Add passkey" in its place.
				( onManageSettings && (
					<Button size="lg" onClick={ onManageSettings }>
						{ __( 'Manage Login Security settings' ) }
					</Button>
				) )
			}
		>
			{ 0 === rows.length && 'empty' === emptyKey && ! isError && (
				<div className={ styles.empty }>
					<span className={ styles.emptyTile } aria-hidden="true">
						<KeyRoundIcon size={ 24 } strokeWidth={ 1.5 } />
					</span>
					<span className={ styles.emptyTitle }>
						{ __( 'No passkeys yet' ) }
					</span>
					<span className={ styles.emptyText }>
						{ __(
							'Passkeys let you sign in using your device instead of a password. They are designed to resist phishing and are unique to each site.'
						) }
					</span>
					<span className={ styles.emptyHint }>
						{ __(
							'Passkeys can be used alongside 2FA. Select Add passkey to register a device.'
						) }
					</span>
				</div>
			) }
			{ /* Loading, withdrawn or unreadable: the shared box, as tall as the
			     empty state above so nothing jumps when the list lands. */ }
			{ 0 === rows.length && ( 'empty' !== emptyKey || isError ) && (
				<NoData
					height={ EMPTY_HEIGHT }
					isLoading={ isLoading }
					unavailable={ isError }
					label={ EMPTY_LABEL[ emptyKey ] }
				/>
			) }
			{ rows.length > 0 && (
				<ul className={ styles.list }>
					{ rows.map( ( { passkey, deviceKind, usage } ) => {
						const Icon = DEVICE_ICONS[ deviceKind ];

						return (
							<li key={ passkey.id } className={ styles.item }>
								<IconTile size="sm">
									<Icon size={ 20 } />
								</IconTile>

								<div className={ styles.details }>
									<span className={ styles.label }>
										{ passkey.label }
									</span>
									<span className={ styles.meta }>
										{ usage }
									</span>
								</div>

								<RowActionsMenu
									label={ sprintf(
										/* translators: %s: the passkey's name. */
										__( 'Actions for %s' ),
										passkey.label
									) }
									items={ [
										{
											key: 'rename',
											label: __( 'Rename' ),
											icon: (
												<PencilLucideIcon size={ 18 } />
											),
											onClick: () =>
												openRename( passkey ),
										},
										{
											key: 'remove',
											label: __( 'Remove passkey' ),
											icon: <Trash2Icon size={ 18 } />,
											onClick: () =>
												openRemove( passkey ),
										},
									] }
								/>
							</li>
						);
					} ) }
				</ul>
			) }

			{ adding && <AddPasskeyDialog onClose={ closeDialog } /> }
			{ renaming && (
				<RenamePasskeyDialog
					passkey={ renaming }
					onClose={ closeDialog }
				/>
			) }
			{ removing && (
				<RemovePasskeyDialog
					passkey={ removing }
					onClose={ closeDialog }
				/>
			) }
		</PageCard>
	);
};
