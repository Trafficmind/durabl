import { __ } from 'lib/i18n';

import { PageCard } from 'components/PageCard';
import { Select } from 'components/Select';
import { SettingRows } from 'components/SettingRows';
import { Toggle } from 'components/Toggle';
import { usePageCaching } from './hooks/usePageCaching';

const TTL_TITLE_ID = 'durabl-cache-page-ttl';

export const PageCaching = () => {
	const {
		enabled,
		staleIfError,
		staleWhileRevalidate,
		ttl,
		ttlOptions,
		ttlPlaceholder,
		unknown,
		switchDisabled,
		optionsDisabled,
		handleToggleEnabled,
		handleToggleStaleIfError,
		handleToggleStaleWhileRevalidate,
		handleTtlChange,
		enabledRowAction,
		staleIfErrorRowAction,
		staleWhileRevalidateRowAction,
	} = usePageCaching();

	const rows = [
		{
			key: 'page-caching',
			title: __( 'Page caching' ),
			description: __( 'Cache full pages on the Trafficmind edge' ),
			onClick: enabledRowAction,
			control: (
				<Toggle
					active={ enabled }
					unknown={ unknown }
					disabled={ switchDisabled }
					onClick={ handleToggleEnabled }
					label={ __( 'Page caching' ) }
				/>
			),
		},
		{
			key: 'page-ttl',
			title: __( 'Page cache TTL' ),
			titleId: TTL_TITLE_ID,
			description: __( 'Set how long the edge keeps your pages' ),
			control: (
				<Select
					options={ ttlOptions }
					value={ ttl }
					placeholder={ ttlPlaceholder }
					onChange={ handleTtlChange }
					disabled={ optionsDisabled }
					ariaLabelledBy={ TTL_TITLE_ID }
					align="right"
					fit
					hug
					compact
				/>
			),
		},
		{
			key: 'serve-when-down',
			title: __( 'Serve pages when site is down' ),
			description: __( 'Show cached pages if your server fails' ),
			onClick: staleIfErrorRowAction,
			control: (
				<Toggle
					active={ staleIfError }
					unknown={ unknown }
					disabled={ optionsDisabled }
					onClick={ handleToggleStaleIfError }
					label={ __( 'Serve pages when site is down' ) }
				/>
			),
		},
		{
			key: 'refresh-in-background',
			title: __( 'Refresh feeds and redirects in background' ),
			description: __(
				'Serve cached feeds and permanent redirects while fetching updates'
			),
			onClick: staleWhileRevalidateRowAction,
			control: (
				<Toggle
					active={ staleWhileRevalidate }
					unknown={ unknown }
					disabled={ optionsDisabled }
					onClick={ handleToggleStaleWhileRevalidate }
					label={ __( 'Refresh feeds and redirects in background' ) }
				/>
			),
		},
	];

	return (
		<PageCard padding="none" rounded>
			<SettingRows variant="padded" rows={ rows } />
		</PageCard>
	);
};
