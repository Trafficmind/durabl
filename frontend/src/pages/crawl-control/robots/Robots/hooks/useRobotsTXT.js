import { useCallback } from '@wordpress/element';
import {
	useRobotsStatusQuery,
	useSwitchRobotsPolicyMutation,
} from '../../../hooks/useRobotsApi';
import { robotsConfiguration } from '../../../edgeConfiguration';

export const useRobotsTXT = () => {
	const robotsQuery = useRobotsStatusQuery( { domainId: null } );
	const policyMutation = useSwitchRobotsPolicyMutation();
	const policy = robotsConfiguration( robotsQuery, {
		saving: policyMutation.isPending,
	} );

	const handlePolicyToggle = useCallback( () => {
		if ( policyMutation.isPending || policy.disabled ) {
			return;
		}
		policyMutation.mutate( { domainId: null, status: ! policy.value } );
	}, [ policy.value, policy.disabled, policyMutation ] );

	return {
		policyEnabled: policy.value,
		policyUnknown: policy.unknown,
		policyNote: policy.note,
		physicalFile: policy.physicalFile,
		notServed: policy.notServed,
		isPolicyToggling: policyMutation.isPending || policy.disabled,
		handlePolicyToggle,
	};
};
