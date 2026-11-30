import { __ } from 'lib/i18n';
import { PageCard } from 'components/PageCard';
import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { Select } from 'components/Select';
import { TextInput } from 'components/TextInput';
import { Toggle } from 'components/Toggle';
import {
	FlaskConicalIcon,
	GaugeIcon,
	KeyRoundIcon,
	LockKeyholeIcon,
	PuzzleIcon,
} from 'assets/icons';

import { Note } from 'components/Note';
import { SettingRows } from 'components/SettingRows';
import { RecaptchaScoreChart } from './RecaptchaScoreChart';
import { THRESHOLD_OPTIONS } from '../../forms/recaptchaForm';
import { KEY_CHECK } from './hooks/siteKeyCheck';
import { useRecaptchaSettingsCard } from './hooks/useRecaptchaSettingsCard';
import styles from './styles.module.css';

const ENABLE_LABEL = __( 'Enable reCAPTCHA' );
const TEST_MODE_LABEL = __( 'Test mode' );
const SITE_KEY_ID = 'tm-ls-recaptcha-site-key';
const SECRET_KEY_ID = 'tm-ls-recaptcha-secret-key';
// The notes a key field points at while they explain it.
const SITE_KEY_NOTE_ID = 'tm-ls-recaptcha-site-key-note';
const KEY_NOTE_ID = 'tm-ls-recaptcha-key-note';
const THRESHOLD_ID = 'tm-ls-recaptcha-threshold';
const ADMIN_CONSOLE_URL = 'https://www.google.com/recaptcha/admin';

const icon = ( Icon ) => <Icon size={ 24 } strokeWidth={ 1.3 } />;

// What the key check said, or what the switch is waiting for. Google refusing
// the site key, and its format, are said in the site key's row; the rest
// beside Save keys.
const KEY_NOTE = {
	[ KEY_CHECK.CHECKING ]: {
		tone: 'info',
		text: __( 'Checking the keys with Google…' ),
	},
	[ KEY_CHECK.WORKS ]: {
		tone: 'success',
		text: __( 'Google accepted these keys on this domain' ),
	},
	[ KEY_CHECK.FAILS ]: {
		tone: 'caution',
		text: __(
			'Google did not accept this site key on this domain, so nothing was saved. Check that it is a reCAPTCHA v3 key and that this domain is on its list.'
		),
	},
	[ KEY_CHECK.UNREACHABLE ]: {
		tone: 'caution',
		text: __(
			'Could not load reCAPTCHA from Google to check the keys, so nothing was saved. Check this browser’s connection to Google and try again.'
		),
	},
	// A key in the wrong format; the route refuses it with the same pattern.
	format: {
		tone: 'caution',
		text: __(
			'A key is 40 characters: letters, digits, hyphens and underscores'
		),
	},
	missing: {
		tone: 'info',
		text: __( 'Save both keys to turn reCAPTCHA on' ),
	},
};

const SECRET_PLACEHOLDER = {
	set: __( 'Saved — enter a new key to replace it' ),
	unset: __( 'Enter the secret key' ),
};

// The sentence stays whole for translators, the link in place of its `%s`.
const CONSOLE_SENTENCE =
	/* translators: %s: link to the reCAPTCHA admin console */
	__( 'Create a v3 key pair in the %s' );
const [ CONSOLE_BEFORE, CONSOLE_AFTER ] = CONSOLE_SENTENCE.split( '%s' );
const SITE_KEY_DESCRIPTION = (
	<>
		{ CONSOLE_BEFORE }
		<a
			className={ styles.link }
			href={ ADMIN_CONSOLE_URL }
			target="_blank"
			rel="noopener noreferrer"
		>
			{ __( 'reCAPTCHA admin console' ) }
		</a>
		{ CONSOLE_AFTER }
	</>
);

/**
 * reCAPTCHA v3 on the sign-in and registration forms: the switch and the
 * threshold, the key pair while the switch is on (saved by its own button once
 * Google has checked it), the score chart and test mode. The switch, the
 * threshold and test mode edit the tab's draft; Save changes stores them.
 */
export const RecaptchaSettingsCard = () => {
	const card = useRecaptchaSettingsCard();
	const note = KEY_NOTE[ card.keyNote ];
	const siteKeyNote = KEY_NOTE[ card.siteKeyNote ];

	const keyRows = [
		{
			key: 'site-key',
			icon: icon( KeyRoundIcon ),
			title: __( 'Site key' ),
			description: SITE_KEY_DESCRIPTION,
			labelFor: SITE_KEY_ID,
			// Said in the row of the field it frames: the site key's format,
			// or Google not accepting it.
			note: siteKeyNote && (
				<Note id={ SITE_KEY_NOTE_ID } tone={ siteKeyNote.tone }>
					{ siteKeyNote.text }
				</Note>
			),
			control: (
				<TextInput
					id={ SITE_KEY_ID }
					value={ card.siteKey }
					invalid={ card.keyErrors.siteKey || card.siteKeyRefused }
					ariaDescribedBy={
						siteKeyNote ? SITE_KEY_NOTE_ID : undefined
					}
					disabled={ card.disabled }
					notCredential
					onChange={ card.setSiteKey }
				/>
			),
		},
		{
			key: 'secret-key',
			icon: icon( LockKeyholeIcon ),
			title: __( 'Secret key' ),
			description: __( 'Kept on the server and never shown again' ),
			labelFor: SECRET_KEY_ID,
			note: (
				<div className={ styles.keyActions } aria-live="polite">
					{ /* No frame draws it: the set's m, as the list's other row
					     actions (Update, Send reminder) are. */ }
					<Button
						variant="neutral"
						size="lg"
						disabled={ ! card.canSaveKeys }
						loading={ card.isSavingKeys }
						onClick={ card.handleSaveKeys }
					>
						{ __( 'Save keys' ) }
					</Button>
					{ note && (
						<Note id={ KEY_NOTE_ID } tone={ note.tone }>
							{ note.text }
						</Note>
					) }
				</div>
			),
			control: (
				<TextInput
					id={ SECRET_KEY_ID }
					value={ card.secretKey }
					placeholder={
						SECRET_PLACEHOLDER[
							card.secretKeySet ? 'set' : 'unset'
						]
					}
					invalid={
						card.keyErrors.secretKey || card.secretKeyRefused
					}
					ariaDescribedBy={
						card.keyErrors.secretKey ? KEY_NOTE_ID : undefined
					}
					disabled={ card.disabled }
					notCredential
					onChange={ card.setSecretKey }
				/>
			),
		},
	];

	return (
		<PageCard
			ref={ card.cardRef }
			basis="100%"
			flush
			title={ __( 'reCAPTCHA' ) }
			subtitle={ __(
				'Protect sign-in and registration forms from bots'
			) }
			contentClassName={ styles.content }
		>
			<SettingRows
				variant="boxed"
				rows={ [
					{
						key: 'enable',
						icon: icon( PuzzleIcon ),
						title: ENABLE_LABEL,
						description: __(
							'Assess sign-in and registration requests without interactive challenges'
						),
						align: 'end',
						onClick: card.disabled ? undefined : card.toggleEnabled,
						control: (
							<Toggle
								active={ card.enabled }
								unknown={ card.unknown }
								disabled={ card.disabled }
								onClick={ card.toggleEnabled }
								label={ ENABLE_LABEL }
							/>
						),
					},
					...( card.enabled ? keyRows : [] ),
					{
						key: 'threshold',
						icon: icon( GaugeIcon ),
						title: __( 'Verification threshold' ),
						description: __(
							'Requests below this score require additional verification'
						),
						titleId: THRESHOLD_ID,
						control: (
							<Select
								options={ THRESHOLD_OPTIONS }
								value={ card.threshold }
								disabled={ card.disabled }
								ariaLabelledBy={ THRESHOLD_ID }
								onChange={ card.setThreshold }
								align="right"
							/>
						),
					},
				] }
			/>

			<RecaptchaScoreChart chart={ card.chart } />

			<SettingRows
				variant="boxed"
				rows={ [
					{
						key: 'test-mode',
						ruledTop: true,
						icon: icon( FlaskConicalIcon ),
						title: TEST_MODE_LABEL,
						description: __(
							'Log scores without blocking requests to help select a threshold'
						),
						align: 'end',
						onClick: card.disabled
							? undefined
							: card.toggleTestMode,
						control: (
							<Toggle
								active={ card.testMode }
								unknown={ card.unknown }
								disabled={ card.disabled }
								onClick={ card.toggleTestMode }
								label={ TEST_MODE_LABEL }
							/>
						),
					},
				] }
			/>

			{ /* Figma 11418:312815: 532px, the warning one sentence of the
			     message rather than `destructive`'s line of its own. */ }
			<ConfirmModal
				open={ card.reset.open }
				title={ __( 'Reset reCAPTCHA statistics?' ) }
				confirmLabel={ __( 'Reset statistics' ) }
				confirmVariant="danger"
				maxWidth={ 532 }
				spaced
				busy={ card.reset.busy }
				onConfirm={ card.reset.confirm }
				onCancel={ card.reset.close }
			>
				<p>
					{ __(
						'Every recorded score is deleted and the chart starts again from zero. This action cannot be undone'
					) }
				</p>
			</ConfirmModal>
		</PageCard>
	);
};
