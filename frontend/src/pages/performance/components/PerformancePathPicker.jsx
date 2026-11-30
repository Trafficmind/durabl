import classNames from 'classnames';
import { Dropdown } from 'components/Dropdown';
import { SearchInput } from 'components/SearchInput';
import { ChevronIcon } from 'assets/icons';
import { __ } from 'lib/i18n';
import { TruncatedLabel } from 'components/TruncatedLabel';
import styles from '../performance.module.css';

export default function PerformancePathPicker( {
	path,
	search,
	options,
	selectedOption,
	isFetchingPaths,
	setSearch,
	handlePathChange,
	handleSearchKeyDown,
	disabled,
	label = __( 'Path' ),
} ) {
	return (
		<Dropdown
			disabled={ disabled }
			menuClassName={ styles.pathMenu }
			trigger={
				<button
					type="button"
					className={ styles.pathTrigger }
					disabled={ disabled }
					aria-label={ label }
				>
					<TruncatedLabel
						bare
						className={ styles.pathTriggerLabel }
						text={ selectedOption.label }
					/>
					<ChevronIcon />
				</button>
			}
		>
			{ ( close ) => (
				<>
					{ /* The search field is the dropdown's first row; it
							     filters the list server-side (debounced inside
							     SearchInput). */ }
					<div className={ styles.pathSearchBox }>
						<SearchInput
							value={ search }
							onChange={ setSearch }
							iconPosition="leading"
							placeholder={ __( 'Search…' ) }
							className={ styles.pathSearch }
							onKeyDown={ ( event ) =>
								handleSearchKeyDown( event, close )
							}
						/>
					</div>
					<div className={ styles.pathOptions }>
						{ options.map( ( option ) => (
							<button
								type="button"
								key={ option.value || 'home' }
								className={ classNames(
									styles.pathOption,
									option.value === path &&
										styles.pathOptionActive
								) }
								onClick={ () => {
									handlePathChange( option );
									close();
								} }
							>
								<TruncatedLabel
									bare
									className={ styles.fillLabel }
									text={ option.label }
								/>
							</button>
						) ) }
						{ isFetchingPaths && (
							<div className={ styles.pathHint }>
								{ __( 'Searching…' ) }
							</div>
						) }
					</div>
				</>
			) }
		</Dropdown>
	);
}
