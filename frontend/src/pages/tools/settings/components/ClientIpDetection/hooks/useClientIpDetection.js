import { __ } from 'lib/i18n';
import { useScrollToHash } from 'hooks/useScrollToHash';
import { useUnsavedForm } from 'components/UnsavedChanges';
import { useIpDetection } from './useIpDetection';
import { checkText } from '../checkText';
import { detectedText, isConfirmed } from '../detectedIp';
import { CURRENT_DETECTION_ID } from '../../../../constants';

// Looked up, never chosen by a ternary between two `__()` calls, which the
// minifier folds into one call the extractor cannot read.
const DETECT_LABEL = {
	idle: __( 'Test again' ),
	pending: __( 'Testing…' ),
};

/**
 * Business hook for Client IP detection on Tools → Settings: the detection
 * settings draft (`useIpDetection`), registered with the page's "Unsaved
 * changes" bar, and what the Detected IP block says: the address this request
 * resolved to, the source it was read from, whether that is the header
 * detection found (`confirmed`), and when the last detection ran — all from
 * the settings read.
 */
export const useClientIpDetection = () => {
	const detection = useIpDetection();
	const landing = useScrollToHash(
		CURRENT_DETECTION_ID,
		! detection.loading
	);

	useUnsavedForm( 'tools-ip-detection', {
		dirty: detection.dirty,
		saving: detection.saving,
		canSave: detection.ready,
		onSave: detection.save,
		onDiscard: detection.discard,
	} );

	const source = detection.view.detected_source;

	return {
		...detection,
		landing,
		detectedText: detectedText( detection.view.detected_ip, source ),
		confirmed: isConfirmed( detection.recommendation, source ),
		checkedText: checkText(
			detection.view.last_check_at,
			detection.view.last_check_result
		),
		detectLabel: DETECT_LABEL[ detection.detecting ? 'pending' : 'idle' ],
	};
};
