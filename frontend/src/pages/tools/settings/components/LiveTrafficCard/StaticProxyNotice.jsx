import { useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { Note } from 'components/Note';
import { StaticProxyChecksDialog } from './StaticProxyChecksDialog';
import { staticProxyNotes } from './staticProxyNotes';
import styles from './styles.module.css';

/**
 * What came of switching static file logging on, and what the site is doing
 * about it now, as short `Note`s under the two static file switches (the notes
 * and their order: `staticProxyNotes()`). The access-rules note links to
 * `StaticProxyChecksDialog`, which lists the checks in full; the card itself
 * carries only the outcome and the risk.
 *
 * @param {Object}      props
 * @param {Object|null} props.check              the last save's `static_proxy_check`
 * @param {boolean}     props.compatSuffix       the stored URL shape uses the suffix
 * @param {boolean}     props.proxyOn            either static file switch is on
 * @param {boolean}     props.securityOnly       the logging mode is Security-related only
 * @param {boolean}     props.accessRulesVisible the server keeps its access rules in
 *                                               files the proxy reads
 */
export const StaticProxyNotice = ( props ) => {
	const [ checksOpen, setChecksOpen ] = useState( false );
	const notes = staticProxyNotes( props );

	if ( ! notes.length ) {
		return null;
	}

	return (
		<div className={ styles.staticNotes }>
			{ notes.map( ( note ) => (
				<Note
					key={ note.key }
					tone={ note.tone }
					fill
					description={
						note.details ? (
							<>
								{ note.description }{ ' ' }
								<Button
									variant="link"
									onClick={ () => setChecksOpen( true ) }
								>
									{ __( 'What Durabl checks' ) }
								</Button>
							</>
						) : (
							note.description
						)
					}
				>
					{ note.title }
				</Note>
			) ) }
			<StaticProxyChecksDialog
				open={ checksOpen }
				onClose={ () => setChecksOpen( false ) }
			/>
		</div>
	);
};
