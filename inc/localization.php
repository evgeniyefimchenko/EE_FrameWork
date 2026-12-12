<?php

// @ee-align 257 | @ee-flow 11>3>8
return [
    'system' => ['scope' => 'public', 'keys' => []],
    'auth' => ['scope' => 'public', 'keys' => [
        'sys.sign_up_text', 'sys.log_in', 'sys.restore_password', 'sys.server_request_error',
        'sys.empty_field', 'sys.invalid_mail_format', 'sys.password_too_short', 'sys.password_mismatch',
        'sys.privacy_policy_acceptance_required', 'sys.personal_data_consent_required',
        'sys.welcome', 'sys.verify_email', 'sys.new_password_in_email',
    ]],
    'dashboard' => ['scope' => 'admin', 'keys' => [
        'sys.data_read_error', 'sys.data_being_saved', 'sys.data_update_error', 'sys.personal_data_updated',
        'sys.loading', 'sys.dashboard_auth_online_load_error',
    ]],
    'filters' => ['scope' => 'admin', 'keys' => [
        'sys.range_from', 'sys.range_to', 'sys.found_count',
    ]],
    'properties' => ['scope' => 'admin', 'keys' => [
        'sys.add', 'sys.insert', 'sys.cancel', 'sys.name', 'sys.value', 'sys.default', 'sys.delete',
        'sys.enter_name', 'sys.property_type_change_confirm',
    ]],
    'imports' => ['scope' => 'admin', 'keys' => [
        'sys.empty_response', 'sys.import_package_not_uploaded', 'sys.import_source_none_selected',
        'sys.import_stage1_complete_first', 'sys.import_types_auto_all', 'sys.import_types_auto_partial',
        'sys.import_meta_filtered_partial', 'sys.import_meta_manual_partial', 'sys.profile_saved',
        'sys.saved', 'sys.error', 'sys.profile_save_failed', 'sys.ajax_error',
    ]],
];
