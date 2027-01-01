// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent obtain one key before submit and never retry registration automatically
const MODAL_TITLE_SIGN_UP = AppCore.getLangVar('sys.sign_up_text');
const MODAL_TITLE_LOG_IN = AppCore.getLangVar('sys.log_in');
const MODAL_TITLE_RESTORE_PASSWORD = AppCore.getLangVar('sys.restore_password');
const requestedReturn = new URLSearchParams(window.location.search).get('return');

/**
 * Анимирует модальное окно в зависимости от типа сообщения: "встряхивание" для ошибки и плавное исчезновение для успеха.
 * @param {string} message Текст сообщения.
 * @param {boolean} isSuccess Флаг, указывающий на успех операции.
 * @returns {Promise<void>} Promise, который выполнится после завершения анимации или исчезновения.
 */
function shakeOrFadeModal(message, isSuccess = false) {
    return new Promise((resolve) => {
        const feedback = $('#auth-feedback');
        feedback
            .removeClass('is-success is-error is-visible')
            .empty();

        if (message) {
            feedback
                .addClass(isSuccess ? 'is-success' : 'is-error')
                .addClass('is-visible')
                .text(message);
        }

        if (isSuccess) {
           $('#loginModal').fadeTo(500, 0.5, resolve);
        } else {
            $('#loginModal .modal-dialog').addClass('shake');
            setTimeout(() => {
                $('#loginModal .modal-dialog').removeClass('shake');
                resolve();
            }, 500);
        }
    });
}

/**
 * Отображает модальное окно с указанным содержимым.
 * @param {string} title Заголовок модального окна.
 * @param {string} contentClassToShow Класс контента для отображения.
 */
function showModalWithContent(title, contentClassToShow) {
    $('.modal-title').text(title);
    $('#loginModal .login-modal-subtitle').toggle(title === MODAL_TITLE_LOG_IN);
    $('.loginBox, .login-footer, .registerBox, .register-footer, .PasswordRecoveryBox, .recovery-footer').hide();
    $(contentClassToShow).show();
    $('#auth-feedback').removeClass('is-success is-error is-visible').empty();
    setTimeout(function () {
        $('#loginModal').modal('show');
    }, 230);
}

/**
 * Открывает модальное окно для входа.
 */
function openLoginModal() {
    showModalWithContent(MODAL_TITLE_LOG_IN, '.loginBox, .login-footer');
}

/**
 * Открывает модальное окно для регистрации.
 */
function openRegisterModal() {
    showModalWithContent(MODAL_TITLE_SIGN_UP, '.registerBox, .register-footer');
    $('#reg_form').trigger('registration:open');
}

/**
 * Открывает модальное окно для восстановления пароля.
 */
function openRecoveryModal() {
    showModalWithContent(MODAL_TITLE_RESTORE_PASSWORD, '.PasswordRecoveryBox, .recovery-footer');
}

$(document).on('click', '[data-auth-modal]', function (event) {
    event.preventDefault();
    const target = $(this).data('auth-modal');
    if (target === 'register') {
        openRegisterModal();
        return;
    }
    if (target === 'recovery') {
        openRecoveryModal();
        return;
    }
    openLoginModal();
});

/**
 * Выполняет AJAX-запрос.
 * @param {string} url URL для запроса.
 * @param {Object} data Данные для отправки.
 * @param {Function} successCallback Функция обратного вызова при успешном запросе.
 */
function performAjaxRequest(url, data, successCallback) {
    AppCore.sendAjaxRequest(
        url,
        data,
        'POST',
        'json',
        successCallback,
        function () {
            const fallbackMessage = AppCore.getLangVar('sys.server_request_error') || 'Server request error.';
            shakeOrFadeModal(fallbackMessage);
        }
    );
}

function isValidEmail(value) {
    const email = String(value || '').trim();
    return email.length <= 255 && /^[^\s@\x00-\x1f\x7f]+@[^\s@\x00-\x1f\x7f]+\.[^\s@\x00-\x1f\x7f]+$/.test(email);
}

function getTrimmedValue(selector) {
    return String($(selector).val() || '').trim();
}

function validateLoginForm() {
    const email = getTrimmedValue('#log_email');
    const password = getTrimmedValue('#log_password');

    if (email === '' || password === '') {
        return AppCore.getLangVar('sys.empty_field') || 'Пустое поле';
    }
    if (!isValidEmail(email)) {
        return AppCore.getLangVar('sys.invalid_mail_format') || 'Неверный формат почты';
    }

    return '';
}

function validateRegisterForm() {
    const email = getTrimmedValue('#reg_email');
    const password = getTrimmedValue('#reg_password');
    const confirmation = getTrimmedValue('#reg_password_confirmation');
    const privacyAccepted = $('#reg_privacy_policy_accepted').is(':checked');
    const consentAccepted = $('#reg_personal_data_consent_accepted').is(':checked');

    if (email === '' || password === '' || confirmation === '') {
        return AppCore.getLangVar('sys.empty_field') || 'Пустое поле';
    }
    if (!isValidEmail(email)) {
        return AppCore.getLangVar('sys.invalid_mail_format') || 'Неверный формат почты';
    }
    if (Array.from(password).length < 5) {
        return AppCore.getLangVar('sys.password_too_short') || 'Пароль слишком короткий';
    }
    if (password !== confirmation) {
        return AppCore.getLangVar('sys.password_mismatch') || 'Пароли не совпадают.';
    }
    if (!privacyAccepted) {
        return AppCore.getLangVar('sys.privacy_policy_acceptance_required') || 'Необходимо принять Политику в отношении обработки персональных данных.';
    }
    if (!consentAccepted) {
        return AppCore.getLangVar('sys.personal_data_consent_required') || 'Необходимо дать согласие на обработку персональных данных.';
    }

    return '';
}

function validateRecoveryForm() {
    const email = getTrimmedValue('#rec_email');
    if (email === '') {
        return AppCore.getLangVar('sys.empty_field') || 'Пустое поле';
    }
    if (!isValidEmail(email)) {
        return AppCore.getLangVar('sys.invalid_mail_format') || 'Неверный формат почты';
    }

    return '';
}

// A transport failure may follow a committed registration. Keep the key for an explicit retry.
function registrationRequest(url, data) {
    return new Promise((resolve) => {
        AppCore.sendAjaxRequest(url, data || {}, data ? 'POST' : 'GET', 'json', resolve, function (xhr) {
            resolve(xhr?.status === 403 || xhr?.status === 405 ? xhr.responseJSON : null);
        });
    });
}

function bindRegistration(form) {
    const actions = document.getElementById('registration_actions');
    const resend = document.getElementById('activation_resend_form');
    const panel = document.getElementById('activation_resend_panel');
    const refresh = document.getElementById('registration_refresh');
    const submit = form.querySelector('[type="submit"]');
    const send = resend.querySelector('[type="submit"]');
    const modal = form.closest('#loginModal');
    const feedback = $(modal || form.closest('[data-auth-surface]')).find('.auth-feedback');
    const key = form.elements.operation_key;
    let started = false;
    let busy = false;
    let lastMessage = '';
    let lastError = false;

    function show(message, error = false) {
        lastMessage = message;
        lastError = error;
        if (modal && $(form).closest('.registerBox').css('display') === 'none') return;
        feedback.removeClass('is-error is-success')
            .toggleClass('is-visible', Boolean(message))
            .addClass(error ? 'is-error' : 'is-success')
            .text(message);
    }

    function lock(pending) {
        busy = pending;
        submit.disabled = pending || !key.value || !refresh.hidden || form.hidden;
        send.disabled = pending || !resend.elements.csrf.value;
    }

    async function prepare() {
        if (started) {
            show(lastMessage, lastError);
            return;
        }
        started = true;
        lock(true);
        try {
            // Only the standalone template needs to obtain its tokens outside the cached page.
            if (!form.dataset.operationCsrf) {
                const tokens = await registrationRequest('/show_login_form?registration_tokens=1');
                if (tokens?.status !== 'ready') throw new Error();
                form.dataset.operationCsrf = tokens.operation_csrf;
                form.elements.csrf.value = tokens.csrf;
                resend.elements.csrf.value = tokens.resend_csrf;
            }
            const result = await registrationRequest('/registration_operation', {csrf: form.dataset.operationCsrf});
            if (result?.status !== 'ready' || !/^[a-f0-9]{64}$/.test(result.operation_key)) throw new Error();
            key.value = result.operation_key;
        } catch {
            refresh.hidden = false;
            show(actions.dataset.unavailable, true);
        } finally {
            lock(false);
        }
    }

    lock(false);
    $(form).on('registration:open', prepare);
    if (!modal) prepare();

    $(form).on('submit', async function (event) {
        event.preventDefault();
        if (busy || submit.disabled) return;
        const error = validateRegisterForm();
        if (error) {
            show(error, true);
            return;
        }
        const email = form.elements.email.value.trim();
        lock(true);
        try {
            const reply = await registrationRequest('/register', new FormData(form));
            if (!reply?.status || !(reply.error || reply.message)) throw new Error();
            if (reply.account === 'created') {
                form.reset();
                key.value = '';
                form.hidden = true;
                panel.hidden = reply.activation !== 'required';
                panel.open = reply.next === 'resend_activation';
                resend.elements.email.value = email;
                $('#log_email').val(email);
                if (reply.status === 'registered_active' && !reply.replayed && reply.session === 'established'
                    && reply.next === 'continue' && /^\/(?![\/\\])/.test(reply.redirect)) {
                    window.location.assign(reply.redirect);
                    return;
                }
            } else if (reply.status === 'operation_invalid' || reply.status === 'registration_conflict') {
                refresh.hidden = false;
            }
            show(reply.error || reply.message, Boolean(reply.error));
        } catch {
            show(actions.dataset.unknown, true);
        } finally {
            lock(false);
        }
    });

    $(resend).on('submit', async function (event) {
        event.preventDefault();
        if (busy || send.disabled) return;
        lock(true);
        try {
            const reply = await registrationRequest('/activation_resend', new FormData(resend));
            if (reply?.status === 'operation_invalid') refresh.hidden = false;
            if (reply?.status !== 'activation_requested' && !reply?.error) throw new Error();
            show(reply.error || reply.message, Boolean(reply.error));
        } catch {
            show(actions.dataset.resendError, true);
        } finally {
            lock(false);
        }
    });
}

$(document).ready(function () {
    const registration = document.getElementById('reg_form');
    if (registration) bindRegistration(registration);
    let registrationFlag = false;
    // Не скрываем форму при клике вне формы
    $('#loginModal').modal({
        backdrop: 'static',
        keyboard: false
    });
    $('#close_button').click(() => {
        let destination = '/';
        try {
            const target = new URL(requestedReturn || '/', window.location.origin);
            if (target.origin === window.location.origin) {
                destination = target.href;
            }
        } catch {
            destination = '/';
        }
        document.location.href = destination;
    });

    // Скрытие формы
    $('#loginModal').on('hidden.bs.modal', () => {
        $('#close_button').click();
    });

    $('#loginModal').modal({
        backdrop: 'static',
        keyboard: false
    });

    $("#log_form").submit(async function (e) {
        e.preventDefault();
        const validationError = validateLoginForm();
        if (validationError !== '') {
            await shakeOrFadeModal(validationError);
            return false;
        }
        const formData = new URLSearchParams($(this).serialize());
        if (requestedReturn) {
            formData.set('return', requestedReturn);
        }
        await performAjaxRequest('/login', formData.toString(), async function (data) {
            if (data.error !== "") {
                await shakeOrFadeModal(data['error']);
            } else {
                const successMessage = data.message !== "" ? data.message : AppCore.getLangVar('sys.welcome') + '!';
                await shakeOrFadeModal(successMessage, true);
                if (data.redirect) {
                    window.location = data.redirect;
                }
            }
        });
    });


    // Отправка формы восстановления пароля
    $("#recovery_form").submit(function () {
        const validationError = validateRecoveryForm();
        if (validationError !== '') {
            shakeOrFadeModal(validationError);
            return false;
        }
        const formData = $(this).serialize();
        performAjaxRequest('/recovery_password', formData, function (data) {
            if (data.error !== "") {
                shakeOrFadeModal(data['error']);
            } else {
                const successMessage = data.message !== "" ? data.message : AppCore.getLangVar('sys.new_password_in_email');
                shakeOrFadeModal(successMessage, true);
            }
        });
        return false;
    });

    // Удаляем пробелы при вводе
    $('#reg_email, #reg_password, #reg_password_confirmation, #rec_email').keyup(function () {
        $(this).val($(this).val().replace(/\s+/g, ''));
    });

    // autocomlete off!important
    function cleanForm() {
        if (!registrationFlag) {
            // A delayed modal event must not erase a registration awaiting confirmation.
            $('#rec_email').val('');
            $('.fa-star').removeClass('fa-star').addClass('fa-star-o');
            $('.badge').hide();
        }
        if ($('.modal-title').text() === MODAL_TITLE_SIGN_UP) {
            registrationFlag = true;
        }
    }

    $('#registration_button').on('click', cleanForm);
    $('#loginModal').on('shown.bs.modal', cleanForm);

    function validatePhone(phone) {
        const filter = /^\+?(\d[\d-. ]+)?(\([\d-. ]+\))?[\d-. ]+\d$/;
        return filter.test(phone);
    }

    if (jQuery().tooltip && $("[data-toggle='tooltip']").length) {
        $('[data-toggle="tooltip"]').tooltip({
            delay: {show: 500, hide: 100},
            trigger: 'hover'
        });
        $('body').click(function () {
            $('[data-toggle="tooltip"]').tooltip('hide');
        });
    }
});
