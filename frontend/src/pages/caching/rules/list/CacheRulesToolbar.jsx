import { __ } from 'lib/i18n';
import { SearchInput } from 'components/SearchInput';
import { Select } from 'components/Select';
import { Button } from 'components/Button';
import { PlusLucideIcon } from 'assets/icons';
import { CACHE_ELIGIBILITY_TYPES } from '../constants';
import s from './styles.module.css';

const ACTION_FILTER_OPTIONS = [
	{ value: '', label: __( 'All actions' ) },
	{
		value: CACHE_ELIGIBILITY_TYPES.ELIGIBLE,
		label: __( 'Eligible for cache' ),
	},
	{ value: CACHE_ELIGIBILITY_TYPES.BYPASS, label: __( 'Bypass cache' ) },
];

const CacheRulesToolbar = ( {
	search,
	onSearchChange,
	actionFilter,
	onActionFilterChange,
	onCreateClick,
	createDisabled = false,
} ) => (
	<div className={ s.toolbar }>
		<SearchInput
			value={ search }
			onChange={ onSearchChange }
			placeholder={ __( 'Search' ) }
			iconPosition="leading"
			className={ s.search }
		/>
		<Select
			options={ ACTION_FILTER_OPTIONS }
			value={ actionFilter }
			onChange={ onActionFilterChange }
			className={ s.actionFilter }
		/>
		<Button
			// Figma draws the glyph at 16px with a 1.3px stroke (1.95 on lucide's 24-unit grid).
			icon={ <PlusLucideIcon size={ 16 } strokeWidth={ 1.95 } /> }
			onClick={ onCreateClick }
			disabled={ createDisabled }
			className={ s.createButton }
		>
			{ __( 'Create rule' ) }
		</Button>
	</div>
);

export default CacheRulesToolbar;
