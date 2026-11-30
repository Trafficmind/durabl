// Mirrors TwoFactorService::METHOD_* — the values the REST routes take and answer.
export const METHOD = {
	TOTP: 'totp',
	EMAIL: 'email',
};

// Mirrors EmailCode::REQUESTABLE_PURPOSES — the action an emailed code authorises.
export const EMAIL_CODE_PURPOSE = {
	SETUP: 'setup',
	SWITCH: 'switch',
	DISABLE: 'disable',
	RECOVERY_CODES: 'recovery_codes',
	ADDRESS: 'address',
	PASSKEY: 'passkey',
};

// Mirrors TwoFactorService::RECOVERY_CODE_LENGTH — sizes the input, the backend validates.
export const RECOVERY_CODE_LENGTH = 10;
