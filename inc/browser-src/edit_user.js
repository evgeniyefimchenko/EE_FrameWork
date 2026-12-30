/*Редактирование профиля пользователя*/
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent issue and revoke the selected credential

$(document).ready(function () {
    setActiveNavLink('/admin/users');

    function updateApiKeyListVisibility() {
        var hasKeys = $('#api-key-list tr[data-key-id]').length > 0;
        $('#api-key-empty').prop('hidden', hasKeys);
        $('#api-key-table').prop('hidden', !hasKeys);
    }
    $("#edit_users").submit(function (event) {
        if (event.isDefaultPrevented()) {
            return;
        }
        event.preventDefault();
        var form = $(this);
        var data = new FormData(form[0]);
        var notify;
        var add = '';
        if (parseInt($("#id_user").data('id')) > 0) {
            add = '/id/' + $("#id_user").data('id');
        }
        notify = actions.showNotification('Please wait, data is being saved.', 'primary');
        AppCore.sendAjaxRequest(
            form.data('action-url') || ('/admin/ajax_user_edit' + add),
            data,
            'POST',
            'json',
            function (data) {
                notify.close();
                if (data.error !== 'no') {
                    actions.showNotification(data.error || 'ERROR', 'danger');
                } else {
                    actions.showNotification(data.message || 'UPDATE SUCCESS', 'primary');
                    if (data.new == 1) {
                        window.location = "/admin/users";
                    } else {
                        window.location = "/admin/user_edit/id/" + data.id;
                    }
                }
            },
            function (jqXHR, textStatus, errorThrown) {
                notify.close();
                actions.showNotification('ERROR', 'danger');
                console.error("AJAX request failed:", textStatus, errorThrown);
                console.error("Response details:", jqXHR.status, jqXHR.responseText);
            }
        );
    });

    $('#generate-api-key-btn').on('click', function () {
        var button = $(this).prop('disabled', true);
        var scopeOption = $('#api-key-scope option:selected');
        var payload = {label: $('#api-key-label').val(), access_scope: scopeOption.val(), csrf: button.data('csrf')};
        AppCore.sendAjaxRequest(button.data('action-url'), payload, 'POST', 'json', function (data) {
            button.prop('disabled', false);
            if (!data || data.error !== 'no') {
                actions.showNotification((data && (data.message || data.error)) || 'ERROR', 'danger');
                return;
            }
            var meta = data.meta;
            var row = $('#api-key-template').clone().removeAttr('id').prop('hidden', false).attr('data-key-id', meta.api_key_id);
            ['label', 'key_prefix', 'created_at'].forEach(function (field) {
                row.find('[data-field="' + field + '"]').text(meta[field]);
            });
            row.find('[data-field="scope"]').text(scopeOption.text());
            $('#api-key-list').prepend(row);
            updateApiKeyListVisibility();
            $('#generated-api-key').prop('hidden', false).attr('data-key-id', meta.api_key_id);
            $('#generated-api-key-output').val(data.api_key).trigger('focus').trigger('select');
            actions.showNotification(button.data('success-text'), 'primary');
        }, function () {
            button.prop('disabled', false);
            actions.showNotification('ERROR', 'danger');
        });
    });

    $('#api-key-list').on('click', '.revoke-api-key', function () {
        var list = $('#api-key-list');
        var button = $(this);
        var row = button.closest('[data-key-id]');
        var id = row.attr('data-key-id');
        if (!id || !window.confirm(list.data('confirm-text') + ' ' + row.find('[data-field="key_prefix"]').text())) {
            return;
        }
        button.prop('disabled', true);
        AppCore.sendAjaxRequest(list.data('revoke-url'), {api_key_id: id, csrf: list.data('csrf')}, 'POST', 'json', function (data) {
            if (!data || data.error !== 'no') {
                button.prop('disabled', false);
                actions.showNotification((data && (data.message || data.error)) || 'ERROR', 'danger');
                return;
            }
            row.remove();
            updateApiKeyListVisibility();
            if ($('#generated-api-key').attr('data-key-id') === id) {
                $('#generated-api-key-output').val('');
                $('#generated-api-key').prop('hidden', true).removeAttr('data-key-id');
            }
            $('#generate-api-key-btn').trigger('focus');
            actions.showNotification(list.data('success-text'), 'primary');
        }, function () {
            button.prop('disabled', false);
            actions.showNotification('ERROR', 'danger');
        });
    });

    $('#new_pass_conf, #new_pass').on('input', function () {
        var pass = $("#new_pass").val();
        var pass_rep = $("#new_pass_conf").val();
        var hasError = false;
        // Проверка на соответствие паролей
        if (pass !== pass_rep) {
            hasError = true;
            $("#new_pass, #new_pass_conf").next('small').text('Passwords do not match');
        }
        // Проверка на длину пароля
        if (pass.length < 5 || pass_rep.length < 5) {
            hasError = true;
            $("#new_pass, #new_pass_conf").next('small').text('Passwords are less than 5 characters long');
        }
        if (hasError) {
            $("#new_pass, #new_pass_conf").removeClass('is-valid').addClass('is-invalid');
            $('#submit').prop('disabled', true);
        } else {
            $("#new_pass, #new_pass_conf").removeClass('is-invalid').addClass('is-valid');
            $("#new_pass, #new_pass_conf").next('small').text('');
            $('#submit').prop('disabled', false);
        }
    });
    $('#phone-input').mask('+7 (000) 000-00-00');  // Маска для российского формата телефона
});
