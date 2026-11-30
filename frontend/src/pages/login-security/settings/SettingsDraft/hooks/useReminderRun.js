import { useEffect, useRef, useState } from '@wordpress/element';
import { _n, sprintf } from 'lib/i18n';
import { useToast } from 'components/Toast';

import { useSendLoginSecurityNotificationMutation } from '../../hooks/useLoginSecuritySettingsApi';
import {
	isResumable,
	newReminderRun,
	sendReminderRun,
} from '../../forms/reminderRun';

/**
 * The setup reminder run, held by the Settings draft provider rather than by the
 * General card: the provider wraps the whole Login Security page and stays
 * mounted across its tabs, while the card unmounts with the Settings tab. Held in
 * the card, a run stopped silently when the operator opened another tab, and the
 * cursor went with it — so the next Send started from the first recipient again.
 *
 * @return {Object} the run, whether a batch is in flight, the open large-send
 *                  question, and the actions on them
 */
export const useReminderRun = () => {
	const notify = useSendLoginSecurityNotificationMutation();
	const toast = useToast();
	// The run in flight, or the one that stopped part way and can be resumed from
	// its cursor; `null` once a run has finished.
	const [ run, setRun ] = useState( null );
	const [ sending, setSending ] = useState( false );
	// `{ pending }` while the large-send question is open, `null` otherwise.
	const [ limit, setLimit ] = useState( null );
	// The provider unmounts only when the page goes; a run stops at its next
	// batch then, since nothing would show it.
	const mounted = useRef( true );
	useEffect( () => {
		mounted.current = true;
		return () => {
			mounted.current = false;
		};
	}, [] );

	// What a finished run did, once.
	const report = ( { sent, failed, total, truncated, recorded } ) => {
		toast.success(
			sprintf(
				/* translators: %d: number of users emailed */
				_n(
					'A reminder was sent to %d user',
					'Reminders were sent to %d users',
					sent
				),
				sent
			)
		);
		if ( failed > 0 ) {
			toast.warning(
				sprintf(
					/* translators: %d: number of reminders that could not be sent */
					_n(
						'%d reminder could not be sent',
						'%d reminders could not be sent',
						failed
					),
					failed
				)
			);
		}
		// The server continues a capped role where this run stopped, so a second
		// Send reaches the rest rather than the same accounts again — unless it
		// stored nothing, because the mail server refused the whole last batch.
		if ( truncated && recorded ) {
			toast.warning(
				sprintf(
					/* translators: %d: number of users the run considered */
					_n(
						'Reached %d user in this role. Send another reminder to reach the rest.',
						'Reached %d users in this role. Send another reminder to reach the rest.',
						total
					),
					total
				)
			);
		}
	};

	// One request per batch, each from where the last one stopped.
	const start = async ( from ) => {
		let latest = from;
		setRun( from );
		setSending( true );
		try {
			const done = await sendReminderRun(
				notify.mutateAsync,
				from,
				( next ) => {
					latest = next;
					if ( mounted.current ) {
						setRun( next );
					}
					return mounted.current;
				}
			);
			if ( mounted.current && done.done ) {
				setRun( null );
				report( done );
			}
		} catch ( error ) {
			if ( ! mounted.current ) {
				return;
			}
			// Kept, so Send resumes from the cursor; any other failure is
			// reported by the shared mutation toast.
			setRun( latest );
			// A run past the large-send threshold is a question, not a failure:
			// the card asks before sending to everyone.
			if ( 'limit_exceeded' === error?.code ) {
				const pending = Number( error?.data?.pending );
				setLimit( {
					pending: Number.isInteger( pending ) ? pending : null,
				} );
			}
		} finally {
			if ( mounted.current ) {
				setSending( false );
			}
		}
	};

	return {
		run,
		sending,
		limit,
		// Resumes a stopped run for the same role and link, or starts a new one.
		send: ( role, url ) => {
			if ( sending ) {
				return;
			}
			start(
				isResumable( run, sending, role, url )
					? run
					: newReminderRun( role, url )
			);
		},
		confirmAll: () => {
			setLimit( null );
			if ( run ) {
				start( { ...run, notifyAll: true } );
			}
		},
		dismissLimit: () => {
			setLimit( null );
			// Nothing was sent yet, so there is nothing to resume.
			if ( run && 0 === run.cursor ) {
				setRun( null );
			}
		},
	};
};
