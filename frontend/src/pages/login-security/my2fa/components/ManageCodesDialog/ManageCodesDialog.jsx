import classNames from 'classnames';
import { createInterpolateElement } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { Button } from 'components/Button';
import { Note } from 'components/Note';
import { ProgressBar } from 'components/ProgressBar';
import { RefreshCwLucideIcon } from 'assets/icons';
import { TwoFactorDialog } from '../../../components/TwoFactorDialog';
import { InfoHint } from '../InfoHint';
import { METHOD } from '../../../twoFactorMethods';
import styles from './styles.module.css';

// Figma draws these lucide glyphs at 1.3 on a 20px grid: 1.56 on their own 24.
const STROKE = 1.56;

// Figma's 503px, plus what the browser's Inter adds: at 503 the note's first
// line broke onto a second row, and "New codes replace the current set" has no
// room to spare beside its button (Figma's own text box overruns its 455px
// panel by a pixel).
const MAX_WIDTH = 510;

/**
 * Backup codes (Figma 11525:324168, 11525:324114, 11525:324482): how many of the set
 * are left, on a bar, and the way to a new set. Only their hashes are stored, so
 * codes already issued cannot be shown again — a new set can. With none left the
 * note turns into a warning, the new set becomes the dialog's one action and
 * there is no Done.
 *
 * @param {Object}   props
 * @param {string}   props.method     `totp` | `email`
 * @param {number}   props.remaining
 * @param {number}   props.total
 * @param {Function} props.onNewCodes
 * @param {Function} props.onDone
 */
export const ManageCodesDialog = ( {
	method,
	remaining,
	total,
	onNewCodes,
	onDone,
} ) => {
	const exhausted = remaining <= 0;
	// Every string is translated before one is chosen (frontend/CLAUDE.md → i18n).
	const descriptions = {
		[ METHOD.EMAIL ]: __(
			'Use these codes if you can’t receive email codes'
		),
		[ METHOD.TOTP ]: __( 'Use these codes if you lose access to your app' ),
	};
	const newSet = {
		left: {
			title: __( 'Need a new set?' ),
			lines: [ __( 'New codes replace the current set' ) ],
		},
		// Two lines, as the design breaks them.
		none: {
			title: __( 'Generate new codes' ),
			lines: [
				sprintf(
					/* translators: %d: codes in a new set */
					_n(
						'You’ll see %d new code once.',
						'You’ll see %d new codes once.',
						total
					),
					total
				),
				_n(
					'Save it somewhere safe',
					'Save them somewhere safe',
					total
				),
			],
		},
	}[ exhausted ? 'none' : 'left' ];

	return (
		<TwoFactorDialog
			size="md"
			onClose={ onDone }
			maxWidth={ MAX_WIDTH }
			title={ __( 'Backup codes' ) }
			description={
				descriptions[ method ] ?? descriptions[ METHOD.TOTP ]
			}
			footerAlign="end"
			footer={
				exhausted ? null : (
					<Button size="lg" onClick={ onDone }>
						{ __( 'Done' ) }
					</Button>
				)
			}
		>
			<div className={ styles.blocks }>
				<div className={ styles.summary }>
					<span className={ styles.count }>
						{ createInterpolateElement(
							sprintf(
								/* translators: 1: unused backup codes, 2: codes in a set; <count> marks the first number */
								__(
									'<count>%1$d</count> of %2$d codes remaining'
								),
								remaining,
								total
							),
							{
								count: (
									<span
										className={ classNames(
											styles.remaining,
											exhausted && styles.remainingNone
										) }
									/>
								),
							}
						) }
					</span>
					<ProgressBar
						value={ remaining }
						max={ total }
						className={ styles.track }
						fillClassName={ styles.fill }
					/>
					{ exhausted ? (
						<Note
							tone="caution"
							fill
							description={ __(
								'If you lose access to your app, you won’t be able to sign in. Generate a new set now'
							) }
						>
							{ __( 'You’ve used all your backup codes' ) }
						</Note>
					) : (
						<InfoHint
							lines={ [
								__(
									'Codes are shown only once, when they are created.'
								),
								__(
									'If you no longer have them, generate a new set'
								),
							] }
						/>
					) }
				</div>
				<div className={ styles.newSet }>
					<div className={ styles.newSetText }>
						<span className={ styles.newSetTitle }>
							{ newSet.title }
						</span>
						<span className={ styles.newSetDescription }>
							{ newSet.lines.map( ( line ) => (
								<span key={ line }>{ line }</span>
							) ) }
						</span>
					</div>
					<Button
						size="lg"
						variant={ exhausted ? 'primary' : 'tertiary' }
						className={ exhausted ? undefined : styles.newCodes }
						icon={ <RefreshCwLucideIcon strokeWidth={ STROKE } /> }
						onClick={ onNewCodes }
					>
						{ __( 'New codes' ) }
					</Button>
				</div>
			</div>
		</TwoFactorDialog>
	);
};
