import { __, _n, sprintf } from 'lib/i18n';
import classNames from 'classnames';

import { Toggle } from 'components/Toggle';
import { Button } from 'components/Button';
import {
	FileTextIcon,
	Clock4Icon,
	CircleCheckBigIcon,
	CircleAlertIcon,
	FilePenLineIcon,
	Trash3Icon,
	HardDriveAltIcon,
	CloudUploadIcon,
	ServerIcon,
} from 'assets/icons';
import { formatShortCount, formatBytes } from 'lib/format';
import { CdnFilesList } from '../components/CdnFilesList';
import { CdnHost } from '../components/CdnHost';
import { CdnCustomHost } from '../components/CdnCustomHost';
import { CdnSftpCredentials } from '../components/CdnSftpCredentials';
import { CdnDataCenters } from '../components/CdnDataCenters';
import { CdnStateCard } from '../components/CdnStateCard';
import { CdnStorageDelete } from '../components/CdnStorageDelete';
import { controlStats, StatKeys } from './hooks/controlStats';
import { LinkReplacementBlocks } from './hooks/linkReplacement';
import { useCdnControl } from './hooks/useCdnControl';
import { clickableRowProps } from '../../../../lib/rowClick';
import { PageToggle } from 'components/PageToggle';
import { PageCard } from 'components/PageCard';
import { PageContainer } from 'components/PageContainer';
import { TruncatedLabel } from 'components/TruncatedLabel';

import cdnStyles from '../../cdn.module.css';
import styles from './styles.module.css';

// Presentation of each tile; the figures come from `controlStats()`.
const STAT_TILES = {
	[ StatKeys.TRACKED ]: {
		label: __( 'Tracked' ),
		Icon: FileTextIcon,
		tone: 'toneAccent',
	},
	[ StatKeys.PENDING ]: {
		label: __( 'Pending' ),
		Icon: Clock4Icon,
		tone: 'toneCaution',
	},
	[ StatKeys.SYNCED ]: {
		label: __( 'Synced' ),
		Icon: CircleCheckBigIcon,
		tone: 'toneSuccess',
	},
	[ StatKeys.MODIFIED ]: {
		label: __( 'Modified' ),
		Icon: FilePenLineIcon,
		tone: 'toneNeutral',
	},
	[ StatKeys.FAILED ]: {
		label: __( 'Failed' ),
		Icon: CircleAlertIcon,
		tone: 'toneCritical',
	},
	[ StatKeys.DELETED ]: {
		label: __( 'Deleted' ),
		Icon: Trash3Icon,
		tone: 'toneCritical',
	},
	[ StatKeys.ORIGIN ]: {
		label: __( 'Kept on site' ),
		Icon: ServerIcon,
		tone: 'toneNeutral',
	},
	[ StatKeys.STORAGE ]: {
		label: __( 'Storage size' ),
		Icon: HardDriveAltIcon,
		tone: 'tonePink',
	},
};

// Keyed by `linkReplacementBlock()`'s answer (`null` → `ALLOWED`), each string
// translated up front so no ternary chooses between two `__()` calls.
const REPLACE_LINKS_ALLOWED = 'allowed';
const REPLACE_LINKS_SUBTITLE = {
	[ LinkReplacementBlocks.DELIVERY_OFF ]: __( 'Enable CDN first' ),
	[ LinkReplacementBlocks.FIRST_SYNC ]: __(
		'Available after initial synchronization across all edge locations'
	),
	[ REPLACE_LINKS_ALLOWED ]: __( 'Rewrite media URLs to the CDN' ),
};

// Keyed by `storageReleased`: a storage that was deleted, or one never
// created. Each string is translated up front.
const STORAGE_MISSING = {
	true: {
		title: __( 'CDN storage was deleted' ),
		text: __(
			'Enable CDN to restore the storage, or to create a new one once the deleted storage has been removed'
		),
	},
	false: {
		title: __( 'CDN storage has not been created yet' ),
		text: __(
			'Turn on Enable CDN to create the storage. Your static files are uploaded to it and kept in sync from then on.'
		),
	},
};

// Storage size is bytes, `null` while unknown; the rest are file counts.
const formatStatValue = ( key, value ) => {
	if ( null === value ) {
		return '—';
	}
	return StatKeys.STORAGE === key
		? formatBytes( value )
		: formatShortCount( value, 2 );
};

const CdnControl = () => {
	const {
		filesUnavailable,
		cdnEnabled,
		replaceLinks,
		storageMissing,
		storageReleased,
		host,
		customHostActive,
		hostLoading,
		hostUnavailable,
		replaceLinksBlock,
		replaceLinksDisabled,
		failedCount,
		handleCdnToggle,
		handleReplaceLinksToggle,
		handleCdnTileClick,
		handleReplaceLinksTileClick,
		settingsLoading,
		enabledPending,
		syncStatus,
		storage,
		files,
		filesLoading,
		total,
		scopeTotal,
		page,
		setPage,
		totalPages,
		perPage,
		handlePerPageChange,
		statusFilter,
		handleStatusFilterChange,
		typeFilter,
		handleTypeFilterChange,
		bySource,
		sourceFilter,
		handleSourceSelect,
		search,
		handleSearchChange,
		sort,
		handleSort,
	} = useCdnControl();

	const stats = controlStats( syncStatus, storage ).map( ( stat ) => ( {
		...stat,
		...STAT_TILES[ stat.key ],
	} ) );

	return (
		<>
			{ storageMissing && (
				<CdnStateCard
					icon={ <CloudUploadIcon width={ 28 } height={ 28 } /> }
					title={ STORAGE_MISSING[ storageReleased ].title }
					text={ STORAGE_MISSING[ storageReleased ].text }
					action={
						! cdnEnabled && (
							<Button
								onClick={ handleCdnToggle }
								disabled={ settingsLoading || enabledPending }
							>
								{ __( 'Enable CDN' ) }
							</Button>
						)
					}
				/>
			) }

			<PageContainer wrap="wrap" className={ styles.wrapper }>
				<PageContainer basis="490px" direction="column">
					<PageCard contentClassName={ styles.toggleRow }>
						<div
							className={ styles.switchTile }
							{ ...clickableRowProps( handleCdnTileClick ) }
						>
							<PageToggle
								className={ classNames(
									cdnStyles.inset,
									styles.toggleTile
								) }
								titleClassName={ styles.toggleTitle }
								subtitleClassName={ styles.toggleSubtitle }
								title={ __( 'Enable CDN' ) }
								active={ cdnEnabled }
								subtitle={ __(
									'Serve assets from the CDN domain'
								) }
								align="flex-start"
								basis="200px"
							>
								<Toggle
									active={ cdnEnabled }
									disabled={
										settingsLoading || enabledPending
									}
									onClick={ handleCdnToggle }
									label={ __( 'Enable CDN' ) }
								/>
							</PageToggle>
						</div>
						<div
							className={ styles.switchTile }
							{ ...clickableRowProps(
								handleReplaceLinksTileClick
							) }
						>
							<PageToggle
								className={ classNames(
									cdnStyles.inset,
									styles.toggleTile
								) }
								titleClassName={ styles.toggleTitle }
								subtitleClassName={ styles.toggleSubtitle }
								title={ __( 'Replace links' ) }
								active={ replaceLinks }
								subtitle={
									<>
										{
											REPLACE_LINKS_SUBTITLE[
												replaceLinksBlock ??
													REPLACE_LINKS_ALLOWED
											]
										}
										{ failedCount > 0 && (
											<span
												className={
													styles.replaceLinksFailed
												}
											>
												{ sprintf(
													/* translators: %d: number of files that failed to upload */
													_n(
														'%d file failed to upload and is served from your site',
														'%d files failed to upload and are served from your site',
														failedCount
													),
													failedCount
												) }
											</span>
										) }
									</>
								}
								align="flex-start"
								basis="200px"
							>
								<Toggle
									active={ replaceLinks }
									disabled={ replaceLinksDisabled }
									onClick={ handleReplaceLinksToggle }
									label={ __( 'Replace links' ) }
								/>
							</PageToggle>
						</div>
					</PageCard>

					<CdnHost
						host={ host }
						loading={ hostLoading }
						unavailable={ hostUnavailable }
						customHostActive={ customHostActive }
					>
						<CdnCustomHost />
					</CdnHost>
				</PageContainer>

				<CdnSftpCredentials basis="513px" />
			</PageContainer>

			<PageCard
				contentClassName={ styles.card }
				title={ __( 'Synchronization' ) }
				subtitle={ __( 'Find new and modified files to synchronize' ) }
				subtitleClassName={ styles.cardSubtitle }
				divided={ false }
			>
				<div className={ styles.stats }>
					{ stats.map( ( { key, label, value, Icon, tone } ) => (
						<div key={ key } className={ styles.statCard }>
							<div className={ styles.statHead }>
								<span
									className={ `${ styles.statIconBox } ${ styles[ tone ] }` }
								>
									<Icon />
								</span>
								<TruncatedLabel
									bare
									className={ styles.statLabel }
									text={ label }
								/>
							</div>
							<span className={ styles.statValue }>
								{ formatStatValue( key, value ) }
							</span>
						</div>
					) ) }
				</div>
			</PageCard>

			<CdnFilesList
				files={ files }
				loading={ filesLoading }
				unavailable={ filesUnavailable }
				total={ total }
				scopeTotal={ scopeTotal }
				page={ page }
				setPage={ setPage }
				totalPages={ totalPages }
				perPage={ perPage }
				onPerPageChange={ handlePerPageChange }
				statusFilter={ statusFilter }
				onStatusFilterChange={ handleStatusFilterChange }
				typeFilter={ typeFilter }
				onTypeFilterChange={ handleTypeFilterChange }
				bySource={ bySource }
				sourceFilter={ sourceFilter }
				onSourceSelect={ handleSourceSelect }
				search={ search }
				onSearchChange={ handleSearchChange }
				sort={ sort }
				onSort={ handleSort }
			/>

			<CdnDataCenters />

			<CdnStorageDelete />
		</>
	);
};

export default CdnControl;
