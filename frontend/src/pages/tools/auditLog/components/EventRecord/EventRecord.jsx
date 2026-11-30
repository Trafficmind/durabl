import { Fragment } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { FilesLucideIcon } from 'assets/icons';
import { Badge, BadgeTones } from 'components/Badge';
import { Button } from 'components/Button';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { boardStroke } from '../../../lib/iconStroke';
import {
	DetailCard,
	DetailField,
	DetailFieldPair,
	shown,
} from '../../../components/DetailCard';
import { CATEGORY_LABEL } from '../../display';
import { useEventRecord } from './hooks/useEventRecord';
import s from './styles.module.css';

// The record's number, by where it comes from. Both are built and one is
// looked up, never chosen by a ternary between two `__()` calls (frontend
// CLAUDE.md → i18n).
const recordTitle = ( id ) => ( {
	action_log: sprintf(
		/* translators: %d: the audit record's number. */
		__( 'Event #%d' ),
		id
	),
	login_attempt: sprintf(
		/* translators: %d: the sign-in's number in Login Security's history. */
		__( 'Sign-in #%d' ),
		id
	),
} );

const COPY_LABEL = {
	idle: __( 'Copy as JSON' ),
	copied: __( 'Copied' ),
};

const Silver = ( { children } ) => (
	<Badge tone={ BadgeTones.SILVER }>{ children }</Badge>
);

/**
 * An open audit record (Figma "Tools-Audit Log"): who did what, through which
 * request, and the parameters it carried (secrets shown as hidden), with its
 * actions.
 *
 * @param {Object} props
 * @param {Object} props.record an events-route item
 */
export const EventRecord = ( { record } ) => {
	const {
		source,
		request,
		hasRequest,
		actor,
		country,
		site,
		events,
		params,
		copied,
		handleCopy,
		profileUrl,
		canBlockIp,
		blocking,
		handleBlockIp,
	} = useEventRecord( record );

	// The header's facts, a rule between each two; what the record lacks is
	// left out.
	const meta = [
		<Silver key="category">
			{ CATEGORY_LABEL[ record.category ] ?? record.category }
		</Silver>,
		request.method && <Silver key="method">{ request.method }</Silver>,
		request.status && (
			<Silver key="status">
				{ sprintf(
					/* translators: %d: an HTTP status code, e.g. 302. */
					__( 'HTTP %d' ),
					request.status
				) }
			</Silver>
		),
		<TruncatedLabel
			bare
			className={ s.time }
			key="time"
			text={ formatDateTimeStamp( record.created_at ) }
		/>,
	].filter( Boolean );

	return (
		<div
			className={ s.panel }
			onClick={ ( e ) => e.stopPropagation() }
			role="presentation"
		>
			<header className={ s.header }>
				<TruncatedLabel
					bare
					className={ s.headerTitle }
					text={ recordTitle( record.id )[ source ] }
				/>
				<div className={ s.headerMeta }>
					{ meta.map( ( item, i ) => (
						<Fragment key={ item.key }>
							{ i > 0 && (
								<span
									className={ s.divider }
									aria-hidden="true"
								/>
							) }
							{ item }
						</Fragment>
					) ) }
				</div>
			</header>

			<div className={ s.columns }>
				{ hasRequest && (
					<DetailCard title={ __( 'Request' ) }>
						<DetailFieldPair
							columns
							fields={ [
								[
									__( 'Method' ),
									request.method && (
										<Silver>{ request.method }</Silver>
									),
								],
								[ __( 'Host' ), request.host ],
							] }
						/>
						<DetailField
							label={ __( 'Path' ) }
							value={ request.path }
						/>
						<DetailFieldPair
							columns
							fields={ [
								[ __( 'Action' ), request.action ],
								[ __( 'Encoding type' ), request.encoding ],
							] }
						/>
						<DetailField
							label={ __( 'Content type' ) }
							value={ request.content_type }
						/>
						<DetailField
							label={ __( 'Referer' ) }
							value={ request.referer }
						/>
					</DetailCard>
				) }

				<DetailCard title={ __( 'Performed by' ) }>
					{ actor ? (
						<>
							<DetailFieldPair
								columns
								fields={ [
									[ __( 'User' ), actor.user ],
									[ __( 'Role' ), actor.role ],
								] }
							/>
							<DetailFieldPair
								columns
								fields={ [
									[ __( 'User ID' ), actor.user_id ],
									[
										__( 'Signed in with' ),
										actor.signed_in_with,
									],
								] }
							/>
							<DetailFieldPair
								columns
								fields={ [
									[ __( 'IP' ), actor.ip ],
									[ __( 'Country' ), country ],
								] }
							/>
							<DetailField
								label={ __( 'User agent' ) }
								value={ actor.user_agent }
							/>
							{ site && (
								<DetailField
									label={ __( 'Site' ) }
									value={ site }
								/>
							) }
						</>
					) : (
						<p className={ s.none }>
							{ __( 'WordPress itself, with no signed-in user' ) }
						</p>
					) }
				</DetailCard>

				<DetailCard
					title={ sprintf(
						/* translators: %d: how many events the record holds. */
						__( 'Events (%d)' ),
						events.length
					) }
				>
					<div className={ s.events }>
						{ events.map( ( event, i ) => (
							<span key={ i } className={ s.value }>
								{ event.title || event.label }
							</span>
						) ) }
					</div>
					{ params.length > 0 && (
						<div className={ s.params }>
							<span className={ s.label }>
								{ __( 'Request parameters' ) }
							</span>
							<dl className={ s.paramList }>
								{ params.map( ( param ) => (
									<Fragment key={ param.key }>
										<dt className={ s.paramKey }>
											{ param.key }
										</dt>
										<dd className={ s.paramValue }>
											{ param.hidden
												? __( 'Hidden' )
												: shown( param.value ) }
										</dd>
									</Fragment>
								) ) }
							</dl>
						</div>
					) }
				</DetailCard>
			</div>

			<div className={ s.actions }>
				<Button
					variant="secondary"
					icon={
						<FilesLucideIcon
							size={ 16 }
							strokeWidth={ boardStroke( 16 ) }
						/>
					}
					onClick={ handleCopy }
				>
					{ COPY_LABEL[ copied ? 'copied' : 'idle' ] }
				</Button>
				{ profileUrl && (
					<Button variant="secondary" href={ profileUrl }>
						{ __( 'View user' ) }
					</Button>
				) }
				{ /* Writing an access rule is a network action — a subsite
				     administrator gets no button. */ }
				{ canBlockIp && (
					<Button
						variant="dangerSubtle"
						loading={ blocking }
						onClick={ handleBlockIp }
					>
						{ __( 'Block IP' ) }
					</Button>
				) }
			</div>
		</div>
	);
};
