import { Button } from 'components/Button';
import { __ } from 'lib/i18n';
import { useObservatoryForm } from '../hooks/useObservatoryForm';
import PerformancePathPicker from './PerformancePathPicker';
import UsageMeter from './UsageMeter';
import styles from '../performance.module.css';
function ObservatoryForm( { onSuccess } ) {
	const form = useObservatoryForm( { onSuccess } );
	return (
		<form onSubmit={ form.handleSubmit } className={ styles.toolbar }>
			<div className={ styles.toolbarRow }>
				<PerformancePathPicker
					{ ...form }
					disabled={ form.isLoading }
				/>
				<Button type="submit" disabled={ form.runDisabled }>
					{ __( 'Run test' ) }
				</Button>
				<UsageMeter
					usage={ form.usage }
					loading={ form.usageLoading }
					error={ form.usageError }
				/>
			</div>
		</form>
	);
}
export default ObservatoryForm;
