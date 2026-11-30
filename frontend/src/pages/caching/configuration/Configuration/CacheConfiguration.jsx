import { __ } from 'lib/i18n';

import { Button } from 'components/Button';
import { Select } from 'components/Select';
import { Toggle } from 'components/Toggle';
import { PageCard } from 'components/PageCard';
import { SettingRows } from 'components/SettingRows';
import CustomPurgeModal from '../components/CustomPurgeModal';
import { PageCaching } from '../components/PageCaching';
import {
	CACHING_LEVEL_OPTIONS,
	CONFIGURATION_BROWSER_TTL_OPTIONS,
} from '../constants';
import { useCacheConfiguration } from './hooks/useCacheConfiguration';

import styles from './styles.module.css';

const CACHING_LEVEL_TITLE_ID = 'durabl-cache-caching-level';
const BROWSER_TTL_TITLE_ID = 'durabl-cache-browser-ttl';

const CacheConfiguration = () => {
	const {
		cacheEnabled,
		canToggleCache,
		handleCacheToggle,
		cacheRowAction,
		devModeRowAction,
		sortQueryRowAction,
		devModeEnabled,
		devModeUnknown,
		sortQueryRowEnabled,
		sortQueryRowUnknown,
		browserCacheTtl,
		browserCacheTtlUnknown,
		browserCacheTtlPlaceholder,
		cachingLevel,
		cachingLevelUnknown,
		cachingLevelPlaceholder,
		disabled,
		showPurgeModal,
		openPurgeModal,
		closePurgeModal,
		isPurging,
		handlePurge,
		handleCachingLevelChange,
		handleTtlChange,
		handleDevModeToggle,
		handleSortQueryRowToggle,
	} = useCacheConfiguration();

	const edgeRows = [
		{
			key: 'edge-cache',
			title: __( 'Edge cache' ),
			description: __(
				'Serve eligible static assets from the Trafficmind edge'
			),
			onClick: cacheRowAction,
			control: (
				<Toggle
					active={ cacheEnabled }
					disabled={ ! canToggleCache }
					onClick={ handleCacheToggle }
					label={ __( 'Edge cache' ) }
				/>
			),
		},
		{
			key: 'caching-level',
			title: __( 'Caching level' ),
			titleId: CACHING_LEVEL_TITLE_ID,
			description: __(
				'Choose how broadly requests are eligible for caching'
			),
			control: (
				<Select
					options={ CACHING_LEVEL_OPTIONS }
					value={ cachingLevelUnknown ? undefined : cachingLevel }
					placeholder={ cachingLevelPlaceholder }
					onChange={ handleCachingLevelChange }
					disabled={ disabled }
					ariaLabelledBy={ CACHING_LEVEL_TITLE_ID }
					align="right"
					fit
					hug
					compact
				/>
			),
		},
		{
			key: 'browser-ttl',
			title: __( 'Browser cache TTL' ),
			titleId: BROWSER_TTL_TITLE_ID,
			description: __( 'Set how long browsers retain cached responses' ),
			control: (
				<Select
					options={ CONFIGURATION_BROWSER_TTL_OPTIONS }
					value={
						browserCacheTtlUnknown ? undefined : browserCacheTtl
					}
					placeholder={ browserCacheTtlPlaceholder }
					onChange={ handleTtlChange }
					disabled={ disabled }
					ariaLabelledBy={ BROWSER_TTL_TITLE_ID }
					align="right"
					fit
					hug
					compact
				/>
			),
		},
		{
			key: 'query-string-optimizer',
			title: __( 'Query string optimizer' ),
			description: __( 'Normalize query strings to improve cache reuse' ),
			onClick: sortQueryRowAction,
			control: (
				<Toggle
					active={ sortQueryRowEnabled }
					unknown={ sortQueryRowUnknown }
					disabled={ disabled }
					onClick={ handleSortQueryRowToggle }
					label={ __( 'Query string optimizer' ) }
				/>
			),
		},
	];

	const maintenanceRows = [
		{
			key: 'development-mode',
			title: __( 'Development mode' ),
			description: __(
				'Temporarily bypass caching while updating your site'
			),
			onClick: devModeRowAction,
			control: (
				<Toggle
					active={ devModeEnabled }
					unknown={ devModeUnknown }
					disabled={ disabled }
					onClick={ handleDevModeToggle }
					label={ __( 'Development mode' ) }
				/>
			),
		},
		{
			key: 'purge',
			title: __( 'Purge edge cache' ),
			description: __( 'Purge cached content from the edge network' ),
			control: (
				<div className={ styles.purgeActions }>
					<Button
						variant="secondary"
						onClick={ openPurgeModal }
						disabled={ isPurging || disabled }
					>
						{ __( 'Custom purge' ) }
					</Button>
					<Button
						onClick={ () => handlePurge( 'all' ) }
						disabled={ isPurging || disabled }
					>
						{ __( 'Full purge' ) }
					</Button>
				</div>
			),
		},
	];

	return (
		<>
			<div className={ styles.pair }>
				<PageCard padding="none" rounded>
					<SettingRows variant="padded" rows={ edgeRows } />
				</PageCard>
				<PageCaching />
			</div>

			<PageCard padding="none" rounded>
				<SettingRows variant="padded" rows={ maintenanceRows } />
			</PageCard>

			<CustomPurgeModal
				show={ showPurgeModal }
				onHide={ closePurgeModal }
				onPurge={ handlePurge }
			/>
		</>
	);
};

export default CacheConfiguration;
