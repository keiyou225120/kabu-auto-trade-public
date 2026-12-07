// 一覧の一括削除（resources/views/components/bulk-delete.blade.php）
//  - 「表示中をすべて選ぶ」：いま画面に出ている行（このページ）のチェックをすべて入れる
//  - 「選択を解除」：すべて外す
//  - 削除ボタン：選んだ件数を出し、確認モーダルで「削除する」を押したらフォームを送信する

document.querySelectorAll('[data-bulk]').forEach((bar) => {
    const id = bar.dataset.bulk;
    const form = document.querySelector(`[data-bulk-form="${id}"]`);
    const modal = document.getElementById(`${id}-modal`);
    const items = () => document.querySelectorAll(`input[data-bulk-item][form="${id}-form"]`);
    const deleteButton = bar.querySelector('[data-bulk-delete]');

    function update() {
        const count = [...items()].filter((item) => item.checked).length;
        bar.querySelector('[data-bulk-count]').textContent = count;
        modal.querySelector('[data-bulk-modal-count]').textContent = count;
        deleteButton.disabled = count === 0;
    }

    function setAll(checked) {
        items().forEach((item) => {
            item.checked = checked;
        });
        update();
    }

    items().forEach((item) => item.addEventListener('change', update));
    bar.querySelector('[data-bulk-all]').addEventListener('click', () => setAll(true));
    bar.querySelector('[data-bulk-none]').addEventListener('click', () => setAll(false));
    deleteButton.addEventListener('click', () => {
        modal.returnValue = '';
        modal.showModal();
    });
    modal.addEventListener('close', () => {
        if (modal.returnValue === 'confirm') {
            form.submit();
        }
    });
    update();
});
