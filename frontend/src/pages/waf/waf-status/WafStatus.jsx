import { __ } from 'lib/i18n';
import { Note } from 'components/Note';
import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { useWafStatus } from './hooks/useWafStatus';
import styles from './styles.module.css';

/**
 * One line above the WAF tabs saying where the rules on the page run, or how far
 * their move to the Trafficmind account has got. A standing state, not an event
 * and not a failed read, so it is a `Note` — no live region, and not the page's
 * `PageErrorBanner`.
 *
 * A partial move offers two ways on: "Try again", and — where every failure is a
 * single row — finishing the move without the items it could not move, behind a
 * confirmation that says the zone's rules replace them: an item that was not saved
 * in the zone is discarded from this server, and one whose deletion the zone refused
 * is restored.
 *
 * Zone settings weaker than this server's add a second line with the choice: use
 * the Trafficmind account's settings, or send this server's to it.
 *
 * While the emergency firewall switch is on and rules are meant to run on this
 * server, a caution line above both says so. It has no action: the switch is
 * turned off on the server only.
 */
export const WafStatus = () => {
	const {
		disabledNotice,
		notice,
		domainHref,
		canRetry,
		handleRetry,
		canFinish,
		confirmingFinish,
		finishing,
		requestFinish,
		cancelFinish,
		confirmFinish,
		settingsReview,
		resolvingSettings,
		takeZoneSettings,
		sendServerSettings,
		canDismiss,
		dismissing,
		handleDismiss,
	} = useWafStatus();

	if ( ! disabledNotice && ! notice && ! settingsReview ) {
		return null;
	}

	return (
		<>
			{ disabledNotice && (
				<Note tone={ disabledNotice.tone } fill>
					<span className={ styles.text }>
						{ disabledNotice.text }
					</span>
				</Note>
			) }
			{ notice && (
				<Note tone={ notice.tone } fill>
					<span className={ styles.text }>
						{ notice.text }
						{ domainHref && (
							<>
								{ ' ' }
								<a
									className={ styles.link }
									href={ domainHref }
								>
									{ __( 'Finish domain setup' ) }
								</a>
							</>
						) }
					</span>
					{ canRetry && (
						<Button
							variant="secondary"
							className={ styles.action }
							disabled={ finishing }
							onClick={ handleRetry }
						>
							{ __( 'Try again' ) }
						</Button>
					) }
					{ canFinish && (
						<Button
							variant="tertiary"
							className={ styles.action }
							disabled={ finishing }
							onClick={ requestFinish }
						>
							{ __( 'Use Trafficmind rules' ) }
						</Button>
					) }
					{ canDismiss && (
						<Button
							variant="tertiary"
							className={ styles.action }
							disabled={ dismissing }
							onClick={ handleDismiss }
						>
							{ __( 'Dismiss' ) }
						</Button>
					) }
				</Note>
			) }
			{ settingsReview && (
				<Note tone="caution" fill>
					<span className={ styles.text }>
						{ settingsReview.text }
					</span>
					<Button
						variant="secondary"
						className={ styles.action }
						disabled={ resolvingSettings }
						onClick={ sendServerSettings }
					>
						{ __( "Use this server's settings" ) }
					</Button>
					<Button
						variant="tertiary"
						className={ styles.action }
						disabled={ resolvingSettings }
						onClick={ takeZoneSettings }
					>
						{ __( 'Use Trafficmind settings' ) }
					</Button>
				</Note>
			) }
			<ConfirmModal
				open={ confirmingFinish }
				title={ __( 'Use the rules in your Trafficmind account?' ) }
				confirmLabel={ __( 'Discard and use Trafficmind rules' ) }
				destructive
				busy={ finishing }
				onConfirm={ confirmFinish }
				onCancel={ cancelFinish }
			>
				{ __(
					'The rules in your Trafficmind account are used from now on. A listed item that could not be saved there is discarded from this server; one deleted on this server that could not be deleted there is restored. Review them on this page afterwards.'
				) }
			</ConfirmModal>
		</>
	);
};
