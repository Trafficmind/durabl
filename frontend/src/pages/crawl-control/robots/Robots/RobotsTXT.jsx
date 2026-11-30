import AvailabilityTable from '../components/AvailabilityTable';
import { useRobotsTXT } from './hooks/useRobotsTXT';
import s from './styles.module.css';

export const RobotsTXT = ( { period } ) => {
	const {
		policyEnabled,
		policyUnknown,
		policyNote,
		physicalFile,
		notServed,
		isPolicyToggling,
		handlePolicyToggle,
	} = useRobotsTXT();

	return (
		<div className={ s.reports }>
			<AvailabilityTable
				period={ period }
				policyEnabled={ policyEnabled }
				policyUnknown={ policyUnknown }
				policyNote={ policyNote }
				physicalFile={ physicalFile }
				notServed={ notServed }
				isPolicyToggling={ isPolicyToggling }
				onPolicyToggle={ handlePolicyToggle }
			/>
		</div>
	);
};
