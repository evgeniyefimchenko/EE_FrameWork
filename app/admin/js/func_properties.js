$(document).ready(function () {
    const translatedHtml = (key) => AppCore.escapeHtml(AppCore.getLangVar(key));

    var nameSuffix = '';
    if (window.location.href.includes('/edit_property/')) {
        nameSuffix = 'default';
    } else {
        nameSuffix = 'value';
    }

    // Открытие модального окна и добавление существующих options в форму
    $(document).on('click', '.openModal', function () {
        var selectId = $(this).data('select-id');
        createModal(selectId);
    });

    // Сохранение новых options и удаление модального окна
    $(document).on('click', '#saveOptions', function () {
        $('input[name=property_data_changed]').val(1);
        var selectId = $(this).data('select-id');
        var defaultId = selectId + '_' + nameSuffix;
        var new_values = '';
        var defaultCount = 0;
        // Подсчитываем количество отмеченных чекбоксов "По умолчанию"
        $('#options-container .option-field .is-default:checked').each(function () {
            defaultCount++;
        });        
        var $select = $('#' + selectId);
        $select.empty(); // Очистка select
        // Установка или удаление атрибута multiple
        if (defaultCount > 1) {
            $select.attr('multiple', 'multiple');
        } else {
            $select.removeAttr('multiple');
        }        
        $('#options-container .option-field').each(function () {
            var key = $(this).find('.key').val();      // value из текстового поля
            var value = $(this).find('.value').val();  // текст
            var isDefault = $(this).find('.is-default').is(':checked'); // чекбокс
            if (key && value) {
                // Экранируем value: убираем или заменяем спецсимволы
                var safeValue = value.replace(/{\|}/g, '').replace(/{\*}/g, '');
                var part = '{|}' + key + '=' + safeValue;
                if (isDefault) {
                    part += '{*}';
                }
                new_values += part;
                // Создаём option
                var $option = new Option(key, value);
                if (isDefault) {
                    $option.setAttribute('selected', 'selected');
                }
                $('#' + selectId).append($option);
            }
        });
        $('#' + defaultId).val(new_values);
        console.log('#' + defaultId, new_values);
        let $selectModal = $('#select_modal_' + selectId);
        $selectModal.modal('hide');
    });

    $(document).on('hidden.bs.modal', '[id^="select_modal_"]', function () {
        const $modal = $(this);
        setTimeout(() => {
            $modal.remove();
        }, 100);
    });

    // Удаление поля ввода
    $(document).on('click', '.removeOptionField', function () {
        $(this).closest('.option-field').remove();
    });

    // Обработчик клика по кнопке добавления/удаления checkbox
    $(document).on('click', '[id$="_add_checkbox_values"]', function () {
        $('input[name=property_data_changed]').val(1);
        var $button = $(this);
        var general_name = $button.attr('data-general-name');
        var $container = $button.closest('.checkbox_container');
        var $newContainer = $container.clone();
        var $parentContainer = $button.closest('.parent_checkbox_container');
        if ($button.find('i').hasClass('fa-plus')) {
            $newContainer.find('input[type="checkbox"]').prop('checked', false);
            $newContainer.find('input[type="text"]').val('');
            let $multi = $newContainer.find('.form-check-input[name$="_multiple]"]');
            $multi.parent('div').prev('span').remove();
            $multi.parent('div').remove();
            $newContainer.find('.fa-plus').removeClass('fa-plus').addClass('fa-minus');
            $newbutton = $newContainer.find('button');
            $newbutton.attr('id', Date.now() + $button.attr('id'));
            $container.parent('div').append($newContainer);
        } else if ($button.find('i').hasClass('fa-minus')) {
            $container.remove();
        }
        updateCheckboxValues('.checkbox_container', $parentContainer, general_name, 'checkbox');
    });

    // Обработчик клика по кнопке добавления/удаления radiobox
    $(document).on('click', '[id$="_add_radio_values"]', function () {
        $('input[name=property_data_changed]').val(1);
        var $button = $(this);
        var general_name = $button.attr('data-general-name');
        var $container = $button.closest('.radio_container');
        var $parentContainer = $button.closest('.parent_radio_container');
        var $newContainer = $container.clone();
        if ($button.find('i').hasClass('fa-plus')) {
            $newContainer.find('input[type="radio"]').prop('checked', false);
            $newContainer.find('input[type="text"]').val('');
            $newContainer.find('.fa-plus').removeClass('fa-plus').addClass('fa-minus');
            $newbutton = $newContainer.find('button');
            $newbutton.attr('id', Date.now() + $button.attr('id'));
            $container.parent('div').append($newContainer);
        } else if ($button.find('i').hasClass('fa-minus')) {
            $container.remove();
        }
        updateCheckboxValues('.radio_container', $parentContainer, general_name, 'radio');
    });

    $(document).on('click', '.choice-option-toggle', function () {
        $('input[name=property_data_changed]').val(1);
        var $button = $(this);
        var $container = $button.closest('.choice-option-container');
        var $parentContainer = $button.closest('.choice-definition-editor');
        var selectorType = $button.data('selector-type') || 'checkbox';
        var $newContainer = $container.clone();

        if ($button.find('i').hasClass('fa-plus')) {
            $newContainer.find('input[type="text"]').val('');
            $newContainer.find('.choice-option-selected').prop('checked', false);
            $newContainer.find('.fa-plus').removeClass('fa-plus').addClass('fa-minus');
            var $newButton = $newContainer.find('.choice-option-toggle');
            $newButton.attr('id', Date.now() + '_' + ($button.attr('id') || 'choice_option'));
            $parentContainer.append($newContainer);
        } else {
            $container.remove();
        }

        updateChoiceOptionIndexes($parentContainer, selectorType);
    });

    // Обработка мультиполей
    $('div.multicheck input:checked').each(function () {
        var name = $(this).attr('name');
        if (name && name.indexOf('_multiple') !== -1) {
            var newName = name.replace('_multiple', '_' + nameSuffix) + '[]';
            if (newName.includes('image_') || newName.includes('file_') || newName.includes('select_') || newName.includes('checkbox_') || newName.includes('radio_')) {
                return; // Пропускаем итерацию, если newName содержит "image_" или "file_"
            }
            var $defaultElement = $('[name="' + newName + '"]');
            var $parentContent = $(this).closest('.property_content'); // Ищем родительский контейнер
            if ($defaultElement.length && !$parentContent.find('a[data-' + nameSuffix + '-name="' + newName + '"]').length) {
                $parentContent.append('<a href="#" class="add-element" data-' + nameSuffix + '-name="' + newName + '">' + translatedHtml('sys.add') + '</a>');
            }
            // Добавляем кнопку удаления для всех элементов после первого
            $parentContent.find('.field_container').each(function (index) {
                if (index > 0 && !$(this).find('.remove-element').length) {
                    var $deleteButton = $('<button type="button" class="btn btn-primary remove-element ms-2"><i class="fa fa-minus"></i></button>');
                    $(this).append($deleteButton); // Добавляем кнопку в конец .field_container
                }
            });
        }
    });
    // Обработка клика по ссылке "Добавить"
    $(document).on('click', '.add-element', function (e) { 
        e.preventDefault();
        var defaultName = $(this).data(nameSuffix + '-name');
        var $defaultElement = $('input[name="' + defaultName + '"], textarea[name="' + defaultName + '"]').first();
        $('input[name=property_data_changed]').val(1);
        if (defaultName.includes('select')) {
            var $hiddenElement = $defaultElement;
            var $selectWrapper = $hiddenElement.next('.input-group').clone();
            var $lastSelect = $defaultElement.closest('.col').find('select').last();
            var selectIdParts = $lastSelect.attr('id').split('_');
            var baseId = selectIdParts[0] + '_' + selectIdParts[1];
            var newIndex = parseInt(selectIdParts[2]) + 1;
            $hiddenElement = $hiddenElement.clone();
            $hiddenElement.attr('id', baseId + '_' + newIndex + '_' + nameSuffix);
            $hiddenElement.val('');
            var $selectElement = $selectWrapper.find('select');
            $selectElement.attr('id', baseId + '_' + newIndex).empty();
            var $spanElement = $selectWrapper.find('span');
            $spanElement.attr('data-select-id', baseId + '_' + newIndex);
            $spanElement.attr('id', baseId + '_' + nameSuffix + '_add_select_values_' + newIndex);
            var $deleteButton = $('<button type="button" class="btn btn-primary remove-element ms-2"><i class="fa fa-minus"></i></button>');
            var $wrapper = $('<div class="cloned-element d-flex align-items-center mb-2"></div>');
            $wrapper.append($hiddenElement).append($selectWrapper).append($deleteButton);
            $defaultElement.closest('.col').append($wrapper);
        } else if ($defaultElement.is('textarea')) {
            var $clone = $defaultElement.clone();
            $clone.val('');
            var $deleteButton = $('<button type="button" class="btn btn-primary remove-element ms-2"><i class="fa fa-minus"></i></button>');
            var $wrapper = $('<div class="cloned-element d-flex align-items-center mb-2"></div>');
            $wrapper.append($clone).append($deleteButton);
            $defaultElement.closest('.col').append($wrapper);
        } else {
            if ($defaultElement.length) {
                var $clone = $defaultElement.clone();
                $clone.val('');
                var $deleteButton = $('<button type="button" class="btn btn-primary remove-element ms-2"><i class="fa fa-minus"></i></button>');
                var $wrapper = $('<div class="cloned-element d-flex align-items-center mb-2"></div>');
                $wrapper.append($clone).append($deleteButton);
                $defaultElement.closest('.col').append($wrapper);
            }
        }
    });
    // Обработка клика по кнопке удаления
    $(document).on('click', '.remove-element', function () {
        $(this).closest('.cloned-element').remove();
        $(this).closest('.field_container').remove();
    });
    // Флаг изменения настроек для сохранения
    $('input[name^=property_data]').change(function () {
        $('input[name=property_data_changed]').val(1);
    });
    // Проверка полей required только у категорий и страниц
    if (nameSuffix === 'value') {
        // Находим родительскую форму элемента #renderPropertiesSetsAccordion
        var parentForm = $('#renderPropertiesSetsAccordion').closest('form');
        parentForm.on('submit', function (e) {
            var hasError = false;
            $('#renderPropertiesSetsAccordion').find('input, textarea').each(function () {
                var $field = $(this);
                if ($field.is('[required]') && (!$field.val() || !$field.val().trim().length)) {
                    // Найти текст ближайшего label
                    var labelText = $field.closest('.form-group').find('label').text() // Если структура предполагает блок form-group
                            || $('label[for="' + $field.attr('id') + '"]').text() // Если используется связка for и id
                            || $field.attr('name'); // Фолбэк, если label отсутствует
                    actions.showNotification(
                            'Поле "' + labelText.trim() + '" обязательно для заполнения!',
                            'danger'
                            );
                    hasError = true;
                    return false;
                }
            });
            if (hasError) {
                e.preventDefault();
            }
        });
    }
    // Установка атрибута required
    $(document).on('click', 'input[name$="_required]"]', function () {
        const checkboxName = $(this).attr('name'); // Например, "property_data[text_0_required]"
        const baseName = checkboxName.replace('required]', nameSuffix); // Получаем "property_data[text_0_"
        const $propertyContent = $(this).closest('.property_content');
        const $targetInput = $propertyContent.find('input[name^="' + baseName + '"], textarea[name^="' + baseName + '"]');
        const isChecked = $(this).is(':checked');
        if ($targetInput.length) {
            if (isChecked) {
                $targetInput.attr('required', 'required');
            } else {
                $targetInput.removeAttr('required');
            }
        }
    });
});

function createModal(selectId) {
    var modalHtml = `
        <div class="modal fade" id="select_modal_` + selectId + `" tabindex="-1" aria-labelledby="exampleModalLabel">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">` + translatedHtml('sys.add') + `</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div id="options-container">
                            <!-- Здесь будут поля для ввода опций -->
                        </div>
                        <button class="btn btn-success mt-2" id="addOptionField" type="button">` + translatedHtml('sys.add') + `</button>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-primary" id="saveOptions" data-select-id="${selectId}">` + translatedHtml('sys.insert') + `</button>
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">` + translatedHtml('sys.cancel') + `</button>
                    </div>
                </div>
            </div>
        </div>`;
    $('body').append(modalHtml);
    
    // Получаем данные из скрытого поля, а не из видимого select
    var nameSuffix = window.location.href.includes('/edit_property/') ? 'default' : 'value';
    var hiddenInputId = selectId + '_' + nameSuffix;
    var rawValue = $('#' + hiddenInputId).val();
    
    if (rawValue && rawValue.startsWith('{|}')) {
        // Разбираем строку, чтобы получить опции и их состояния
        var optionsStr = rawValue.substring(3); // Убираем начальный '{|}'
        var optionsArr = optionsStr.split('{|}');
        
        optionsArr.forEach(function(opt) {
            if (opt) {
                var isDefault = opt.endsWith('{*}');
                var cleanOpt = isDefault ? opt.slice(0, -3) : opt;
                var parts = cleanOpt.split('=');
                var key = parts[0];
                var value = parts.length > 1 ? parts[1] : '';
                addOptionField(value, key, isDefault); // ВНИМАНИЕ: key и value поменялись местами согласно вашей логике в addOptionField
            }
        });
    } else {
        // Фоллбэк: если скрытое поле пустое, читаем из видимого select (для самого первого открытия)
        $('#' + selectId + ' option').each(function () {
            var value = $(this).text(); // текст, который видит пользователь
            var key = $(this).val();     // значение option
            var isDefault = $(this).is(':selected');
            addOptionField(value, key, isDefault);
        });
    }
    // Отображение модального окна
    let $modal = $('#select_modal_' + selectId);
    // Показываем модальное окно
    $modal.modal('show');
    // Убедимся, что aria-hidden удалён, когда модальное окно открыто
    $modal.removeAttr('aria-hidden');
    // Добавление нового поля по клику
    $('#addOptionField').click(function () {
        addOptionField();
    });
}

function addOptionField(key = '', value = '', isDefault = false) {
    var rand = Date.now();
    var fieldHtml = `
        <div class="option-field mb-2 d-flex align-items-center">
            <label for="keyInput${rand}" class="me-2">` + translatedHtml('sys.name') + `:</label>
            <input type="text" id="keyInput${rand}" class="form-control key me-2" placeholder="` + translatedHtml('sys.name') + `" value="${value}">
            
            <label for="valueInput${rand}" class="me-2">` + translatedHtml('sys.value') + `:</label>
            <input type="text" id="valueInput${rand}" class="form-control value me-2" placeholder="` + translatedHtml('sys.value') + `" value="${key}">
            
            <!-- Чекбокс "По умолчанию" -->
            <div class="form-check me-2">
                <input class="form-check-input is-default" type="checkbox" id="defaultInput${rand}" ${isDefault ? 'checked' : ''}>
                <label class="form-check-label" for="defaultInput${rand}">` + translatedHtml('sys.default') + `</label>
            </div>
            
            <button class="btn btn-danger ms-2 removeOptionField" type="button">` + translatedHtml('sys.delete') + `</button>
        </div>`;
    $('#options-container').append(fieldHtml);
}

function updateCheckboxValues(container, $parentContainer, general_name, type) {
    var count = 0;
    $parentContainer.find(container).each(function (index) {
        $(this).find('input[type="' + type + '"]').val(index);
        count = count + 1;
    });
    $('#' + general_name + '_count').val(count);
}

function updateChoiceOptionIndexes($parentContainer, selectorType) {
    $parentContainer.find('.choice-option-container').each(function (index) {
        $(this).find('.choice-option-selected').attr('type', selectorType).val(index);
        var $button = $(this).find('.choice-option-toggle');
        var $icon = $button.find('i');
        if (index === 0) {
            $icon.removeClass('fa-minus').addClass('fa-plus');
        } else {
            $icon.removeClass('fa-plus').addClass('fa-minus');
        }
    });
}
