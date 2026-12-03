/*Редактирование типа категорий*/
$(document).ready(function () {
    setActiveNavLink('/admin/types_categories');
    const boxes = $('#features-tab-pane input[type="checkbox"]');
    const direct = new Set(boxes.filter(':checked:enabled').map(function () { return this.value; }).get());
    let inherited = new Set(boxes.filter(':disabled').map(function () { return this.value; }).get());
    let request = 0;

    function displayAssignments() {
        boxes.each(function () {
            const own = direct.has(this.value);
            this.checked = own || inherited.has(this.value);
            this.disabled = !own && inherited.has(this.value);
        });
    }
    boxes.on('change', function () {
        if (this.checked) {
            direct.add(this.value);
        } else {
            direct.delete(this.value);
        }
        displayAssignments();
    });
    $('#description-input').on('focus blur', function () {
        $(this).val($.trim(this.value));
    });
    $('#type_id-input').on('change', function () {
        const parentId = Number(this.value);
        const currentRequest = ++request;
        inherited = new Set();
        displayAssignments();
        if (parentId > 0) {
            AppCore.sendAjaxRequest('/admin/getParentCategoriesType', {type_id: parentId}, 'POST', 'json', function (response) {
                if (currentRequest === request) {
                    inherited = new Set((response.all_sets_ids || []).map(String));
                    displayAssignments();
                }
            });
        }
    }).trigger('change');
    AppCore.setupTabEventListeners();
    AppCore.handleTabsFromUrl();    
});
