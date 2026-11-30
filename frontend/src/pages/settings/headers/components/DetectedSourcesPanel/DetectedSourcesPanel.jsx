import { __, sprintf } from 'lib/i18n';
import { joinSentences } from 'lib/sentences';
import { XIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { Drawer } from 'components/Drawer';
import ErrorBanner from 'components/ErrorBanner';
import { IconButton } from 'components/IconButton';
import { NoData } from 'components/NoData';
import { Note } from 'components/Note';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { DetectedSourceRow } from '../DetectedSourceRow';
import { SourcePagesScreen } from '../SourcePagesScreen';
import { SLOT, withSlot } from '../../learning';
import { useDetectedSourcesPanel } from './hooks/useDetectedSourcesPanel';
import styles from './styles.module.css';

// A group's heading: its CSP row, then how many sources it lists.
const GroupHeading = ( { directive, count } ) => {
	const [ before, , after ] = withSlot(
		sprintf(
			/* translators: 1: a CSP directive, e.g. script-src, 2: how many sources it lists. */
			__( '%1$s · %2$d' ),
			SLOT,
			count
		),
		null
	);
	return (
		<h3
			className={ styles.groupTitle }
			tabIndex={ -1 }
			data-group-heading=""
		>
			{ before }
			<span className={ styles.groupDirective }>{ directive }</span>
			{ after }
		</h3>
	);
};

/**
 * The "Detected sources" panel of CSP learning mode (Settings design,
 * Detected sources): its own head, the notes, the Pending / Allowed /
 * Dismissed tabs over the sources grouped by CSP row, and Allow all pending
 * with Done pinned at the foot; or one source's screen. Pure render: the
 * logic is `useDetectedSourcesPanel`.
 *
 * @param {Object}   props
 * @param {boolean}  props.open    whether the panel is open
 * @param {boolean}  props.active  whether the Security headers tab is open
 * @param {Function} props.onClose closes the panel
 */
export const DetectedSourcesPanel = ( { open, active, onClose } ) => {
	const panel = useDetectedSourcesPanel( { open, active } );

	return (
		<Drawer
			open={ open }
			onClose={ onClose }
			label={ __( 'Detected sources' ) }
			widthRatio={ 0.375 }
			className={ styles.drawer }
		>
			{ /* Escape on a source's screen is caught here, before the
			     panel's own handler closes it. */ }
			{ /* eslint-disable-next-line jsx-a11y/no-static-element-interactions */ }
			<div
				ref={ panel.panelRef }
				className={ styles.panel }
				onKeyDown={ panel.onKeyDown }
			>
				{ null !== panel.sourceId ? (
					<SourcePagesScreen
						id={ panel.sourceId }
						dirty={ panel.dirty }
						busy={ panel.busy }
						onAction={ panel.onAction }
						onBack={ panel.onBack }
						onMissing={ panel.onMissing }
						onClose={ onClose }
					/>
				) : (
					<div ref={ panel.listRef } className={ styles.list }>
						<div className={ styles.head }>
							<div className={ styles.headText }>
								<h2 className={ styles.title }>
									{ __( 'Detected sources' ) }
								</h2>
								{ panel.since && (
									<p className={ styles.since }>
										{ panel.since }
									</p>
								) }
							</div>
							<IconButton
								label={ __( 'Close' ) }
								onClick={ onClose }
							>
								<XIcon size={ 20 } />
							</IconButton>
						</div>
						<div ref={ panel.scrollRef } className={ styles.body }>
							<SegmentedTabs
								size="md"
								tabs={ panel.tabs }
								activeKey={ panel.tab }
								onSelect={ panel.onSelectTab }
								label={ __( 'Detected sources by status' ) }
							/>
							<Note fill>{ panel.unverified }</Note>
							{ panel.truncated && (
								<Note tone="caution" fill>
									{ panel.truncated }
								</Note>
							) }
							{ panel.dirty && (
								<Note tone="caution" fill>
									{ __(
										'Save or discard your changes to the Content Security Policy to allow or remove sources'
									) }
								</Note>
							) }
							{ panel.error && (
								<ErrorBanner
									error={ panel.error }
									onRetry={ panel.onRetry }
									flush
								/>
							) }
							{ ! panel.error && ! panel.groups.length && (
								<div>
									<NoData
										height={ 160 }
										label={ panel.emptyText }
									/>
								</div>
							) }
							{ panel.groups.map( ( group ) => (
								<section
									key={ group.directive }
									className={ styles.group }
									data-group={ group.directive }
								>
									<div className={ styles.groupHead }>
										<GroupHeading
											directive={ group.directive }
											count={ group.sources.length }
										/>
										{ panel.pending && (
											<Button
												variant="link"
												disabled={
													! panel.canAllowGroup(
														group
													)
												}
												ariaLabel={ sprintf(
													/* translators: %s: a CSP directive, e.g. script-src */
													__(
														'Allow all pending sources in %s'
													),
													group.directive
												) }
												onClick={ () =>
													panel.onAllowGroup( group )
												}
											>
												{ __( 'Allow all' ) }
											</Button>
										) }
									</div>
									<ul className={ styles.sources }>
										{ group.sources.map( ( source ) => (
											<DetectedSourceRow
												key={ source.id }
												source={ source }
												directive={ group.directive }
												dirty={ panel.dirty }
												busy={ panel.busy }
												onAction={ panel.onAction }
												onOpen={ panel.onOpenSource }
											/>
										) ) }
									</ul>
								</section>
							) ) }
						</div>
						<div className={ styles.footer }>
							<Button
								variant="secondary"
								disabled={ ! panel.canAllowPending }
								onClick={ panel.onAllowPending }
							>
								{ __( 'Allow all pending' ) }
							</Button>
							<Button onClick={ onClose }>
								{ __( 'Done' ) }
							</Button>
						</div>
					</div>
				) }
			</div>
			<ConfirmModal
				open={ Boolean( panel.sensitive ) }
				title={ panel.sensitiveTitle }
				confirmLabel={ __( 'Allow' ) }
				onConfirm={ panel.onConfirmSensitive }
				onCancel={ panel.onCancelSensitive }
			>
				{ joinSentences(
					__( 'This source weakens the policy on every page' ),
					__( 'Allow it only if your site needs it' )
				) }
			</ConfirmModal>
		</Drawer>
	);
};
