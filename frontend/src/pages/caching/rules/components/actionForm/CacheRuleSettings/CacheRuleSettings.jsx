import { __ } from 'lib/i18n';
import { Select } from 'components/Select';
import { Toggle } from 'components/Toggle';
import { Field } from '../../fields';
import {
	BROWSER_TTL_MODE_OPTIONS,
	BROWSER_TTL_MODE_TYPES,
	EDGE_TTL_MODE_OPTIONS,
	EDGE_TTL_MODE_TYPES,
	RULES_BROWSER_TTL_OPTIONS,
	RULES_EDGE_TTL_OPTIONS,
} from '../../../constants';
import s from './styles.module.css';
import { clickableRowProps } from '../../../../../../lib/rowClick';

/* Mode select (grows) + fixed-width TTL select, per the Figma drawer rows. */
const TTLSetting = ( {
	label,
	mode,
	ttl,
	onModeChange,
	onTTLChange,
	options,
	ttlOptions,
	ttlDisabled,
} ) => (
	<div className={ s.ttlRow }>
		<Field label={ label } className={ s.grow }>
			<Select
				size="lg"
				options={ options }
				value={ mode }
				onChange={ onModeChange }
			/>
		</Field>
		<Field label={ __( 'Time to live' ) } className={ s.ttl }>
			<Select
				size="lg"
				options={ ttlOptions }
				value={ ttl }
				onChange={ onTTLChange }
				placeholder={ __( 'Select TTL' ) }
				disabled={ ttlDisabled }
			/>
		</Field>
	</div>
);

export const EdgeTTLSetting = ( { value, onChange } ) => {
	const mode = value?.mode || '';

	const handleModeChange = ( newMode ) =>
		onChange(
			newMode === EDGE_TTL_MODE_TYPES.OVERRIDE_ORIGIN
				? { mode: newMode }
				: { mode: newMode, default: undefined }
		);

	return (
		<TTLSetting
			label={ __( 'Edge TTL' ) }
			mode={ mode }
			ttl={ value?.default || '' }
			onModeChange={ handleModeChange }
			onTTLChange={ ( ttl ) =>
				onChange( { ...value, default: Number( ttl ) } )
			}
			options={ EDGE_TTL_MODE_OPTIONS }
			ttlOptions={ RULES_EDGE_TTL_OPTIONS }
			ttlDisabled={ mode !== EDGE_TTL_MODE_TYPES.OVERRIDE_ORIGIN }
		/>
	);
};

export const BrowserTTLSetting = ( { value, onChange } ) => {
	const mode = value?.mode || '';

	const handleModeChange = ( newMode ) =>
		onChange(
			newMode === BROWSER_TTL_MODE_TYPES.OVERRIDE_ORIGIN
				? { mode: newMode }
				: { mode: newMode, default: undefined }
		);

	return (
		<TTLSetting
			label={ __( 'Browser TTL' ) }
			mode={ mode }
			ttl={ value?.default || '' }
			onModeChange={ handleModeChange }
			onTTLChange={ ( ttl ) =>
				onChange( { ...value, default: Number( ttl ) } )
			}
			options={ BROWSER_TTL_MODE_OPTIONS }
			ttlOptions={ RULES_BROWSER_TTL_OPTIONS }
			ttlDisabled={ mode !== BROWSER_TTL_MODE_TYPES.OVERRIDE_ORIGIN }
		/>
	);
};

const ToggleRow = ( { label, checked, onChange } ) => (
	<div
		className={ s.toggleRow }
		{ ...clickableRowProps( () => onChange( ! checked ) ) }
	>
		<Toggle
			active={ checked }
			onClick={ () => onChange( ! checked ) }
			label={ label }
		/>
		<span className={ s.toggleLabel }>{ label }</span>
	</div>
);

export const CacheKeySetting = ( { value, onChange } ) => {
	const update = ( updates ) => onChange( { ...value, ...updates } );
	return (
		<div className={ s.setting }>
			<h3 className={ s.settingTitle }>{ __( 'Cache Key' ) }</h3>
			<div className={ s.toggleList }>
				<ToggleRow
					label={ __( 'Cache by device type' ) }
					checked={ value?.cache_by_device_type ?? false }
					onChange={ ( val ) =>
						update( { cache_by_device_type: val } )
					}
				/>
				<ToggleRow
					label={ __( 'Ignore query string' ) }
					checked={ value?.ignore_query_string ?? false }
					onChange={ ( val ) =>
						update( { ignore_query_string: val } )
					}
				/>
			</div>
		</div>
	);
};

export const OriginErrorPassSetting = ( { value, onChange } ) => (
	<div className={ s.setting }>
		<h3 className={ s.settingTitle }>
			{ __( 'Origin error page pass-through' ) }
		</h3>
		<ToggleRow
			label={ __( 'Use origin error page pass-through' ) }
			checked={ value ?? false }
			onChange={ onChange }
		/>
	</div>
);

export const OriginCacheControlSetting = ( { value, onChange } ) => (
	<div className={ s.setting }>
		<h3 className={ s.settingTitle }>{ __( 'Origin cache control' ) }</h3>
		<ToggleRow
			label={ __( 'Use origin cache control' ) }
			checked={ value ?? false }
			onChange={ onChange }
		/>
	</div>
);
