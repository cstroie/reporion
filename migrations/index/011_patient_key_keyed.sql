-- 2026-12-17 (D11 amended): the patient keys are kept keyed (Support\PatientKey::keyed(), an HMAC
-- under a key derived from the session secret) instead of a plain sha256 of the CNP or name. Rows
-- indexed before hold the plain hash and no longer match what is looked up: they are marked
-- drifted here (index:verify, doctor) until `bin/reporion index:rebuild` writes them again.
UPDATE pages SET body_sha = '' WHERE patient_key IS NOT NULL OR patient_key_weak IS NOT NULL;
