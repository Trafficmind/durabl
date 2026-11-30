import { __ } from 'lib/i18n';
import { Select } from 'components/Select';
import { Field } from '../../fields';
import {
	CACHE_ELIGIBILITY_OPTIONS,
	CACHE_ELIGIBILITY_TYPES,
} from '../../../constants';
import {
	BrowserTTLSetting,
	CacheKeySetting,
	EdgeTTLSetting,
	OriginCacheControlSetting,
	OriginErrorPassSetting,
} from '../CacheRuleSettings/CacheRuleSettings';
import s from './styles.module.css';

const RuleActionForm = ( {
	cacheAction,
	setCacheAction,
	edgeTTL,
	setEdgeTTL,
	browserTTL,
	setBrowserTTL,
	cacheKey,
	setCacheKey,
	originPass,
	setOriginPass,
	originCache,
	setOriginCache,
} ) => {
	const isEligible = cacheAction !== CACHE_ELIGIBILITY_TYPES.BYPASS;

	return (
		<div className={ s.fields }>
			<Field label={ __( 'Cache status' ) }>
				<Select
					size="lg"
					options={ CACHE_ELIGIBILITY_OPTIONS }
					value={ cacheAction }
					onChange={ setCacheAction }
				/>
			</Field>

			{ isEligible && (
				<EdgeTTLSetting value={ edgeTTL } onChange={ setEdgeTTL } />
			) }

			<BrowserTTLSetting
				value={ browserTTL }
				onChange={ setBrowserTTL }
			/>

			{ isEligible && (
				<>
					<OriginCacheControlSetting
						value={ originCache }
						onChange={ setOriginCache }
					/>
					<CacheKeySetting
						value={ cacheKey }
						onChange={ setCacheKey }
					/>
					<OriginErrorPassSetting
						value={ originPass }
						onChange={ setOriginPass }
					/>
				</>
			) }
		</div>
	);
};

export default RuleActionForm;
