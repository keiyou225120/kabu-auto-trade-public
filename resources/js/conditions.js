// 売買ルールの画面（docs/04 §4〜6）
//  - 登録・編集フォーム：行の追加・削除、予算と株価上限の最大値の表示、上下関係のプルダウン更新、売りグループの表示切り替え
//  - 一覧・詳細：削除の確認モーダル

const numberFormat = new Intl.NumberFormat('ja-JP');

// ---- 削除の確認モーダル ----
const deleteModal = document.getElementById('delete-modal');
const deleteForm = document.querySelector('[data-delete-form]');

if (deleteModal && deleteForm) {
    document.querySelectorAll('[data-delete-url]').forEach((button) => {
        button.addEventListener('click', () => {
            deleteForm.action = button.dataset.deleteUrl;
            deleteModal.querySelector('[data-delete-name]').textContent = button.dataset.deleteName;
            deleteModal.returnValue = '';
            deleteModal.showModal();
        });
    });

    deleteModal.addEventListener('close', () => {
        if (deleteModal.returnValue === 'confirm') {
            deleteForm.submit();
        }
    });
}

// ---- 登録・編集フォーム ----
const form = document.querySelector('[data-condition-form]');

if (form) {
    const capitalInput = form.querySelector('[data-capital]');
    const holdingsInput = form.querySelector('[data-holdings]');
    const priceMaxInput = form.querySelector('[data-price-max]');
    let nextKey = Date.now(); // 新しい行の番号。既存の行と重ならなければ何でもよい

    // docs/02：予算 ＝ floor(運用金額 ÷ 銘柄数)、上限の最大値 ＝ floor(予算 ÷ 100)
    function budget() {
        const capital = Number.parseInt(capitalInput.value, 10);
        const holdings = Number.parseInt(holdingsInput.value, 10);
        if (!(capital >= 1) || !(holdings >= 1)) {
            return null;
        }
        const perStock = Math.floor(capital / holdings);
        return { perStock, maxPrice: Math.floor(perStock / 100) };
    }

    function updateBudget() {
        const result = budget();
        form.querySelector('[data-budget]').textContent = result ? numberFormat.format(result.perStock) : '-';
        form.querySelector('[data-max-price]').textContent = result ? numberFormat.format(result.maxPrice) : '-';
    }

    capitalInput.addEventListener('input', updateBudget);
    holdingsInput.addEventListener('input', updateBudget);
    form.querySelector('[data-set-max-price]').addEventListener('click', () => {
        const result = budget();
        if (result) {
            priceMaxInput.value = result.maxPrice;
        }
    });

    // 上下関係・抜け条件のプルダウンの選択肢を、株価といま入力されている買い MA の期間に合わせる
    function updateMaSelects() {
        const periods = [...form.querySelectorAll('[data-ma-period]')]
            .map((input) => input.value.trim())
            .filter((value, index, all) => value !== '' && all.indexOf(value) === index);

        form.querySelectorAll('[data-ma-select]').forEach((select) => {
            const selected = select.value;
            const options = [new Option('選択', '')];
            if ('withPrice' in select.dataset) {
                options.push(new Option('株価', 'price', false, selected === 'price'));
            }
            periods.forEach((period) => options.push(new Option(`MA${period}`, period, false, period === selected)));
            select.replaceChildren(...options);
        });
    }

    form.addEventListener('input', (event) => {
        if (event.target.matches('[data-ma-period]')) {
            updateMaSelects();
        }
    });

    // 行数が上限・下限に達したら、追加・削除ボタンを押せなくする
    function updateRowButtons(container) {
        const count = container.querySelectorAll(':scope > [data-row]').length;
        const addButton = form.querySelector(`[data-add-row="${container.dataset.rows}"]`);
        addButton.disabled = count >= Number(container.dataset.max);
        container.querySelectorAll('[data-remove-row]').forEach((button) => {
            button.disabled = count <= Number(container.dataset.min);
        });
    }

    form.querySelectorAll('[data-rows]').forEach((container) => {
        const name = container.dataset.rows;
        const template = form.querySelector(`[data-template="${name}"]`);

        form.querySelector(`[data-add-row="${name}"]`).addEventListener('click', () => {
            const html = template.innerHTML.replaceAll('__KEY__', String(nextKey++));
            container.insertAdjacentHTML('beforeend', html);
            updateMaSelects();
            updateRowButtons(container);
        });

        container.addEventListener('click', (event) => {
            const button = event.target.closest('[data-remove-row]');
            if (button && !button.disabled) {
                button.closest('[data-row]').remove();
                updateMaSelects();
                updateRowButtons(container);
            }
        });

        updateRowButtons(container);
    });

    // 売りグループ：ON にしたグループだけ入力欄を出す
    form.querySelectorAll('[data-group-toggle]').forEach((checkbox) => {
        const group = form.querySelector(`[data-group="${checkbox.dataset.groupToggle}"]`);
        const sync = () => group.classList.toggle('hidden', !checkbox.checked);
        checkbox.addEventListener('change', sync);
        sync();
    });

    // 並べ方：期間の欄は「MA 1 本」と「値動きの大きさ」のときだけ出す（出していない欄は無効にして送らない）。
    // 評価係数の列は「MA 上昇率 × 評価係数の合計」のときだけ出す（値は隠しても送るので、保存した係数は残る）
    const scoreSource = form.querySelector('[data-score-source]');
    function syncScore() {
        form.querySelectorAll('[data-score-period-for]').forEach((box) => {
            const active = box.dataset.scorePeriodFor === scoreSource.value;
            box.classList.toggle('hidden', !active);
            box.querySelectorAll('select').forEach((select) => { select.disabled = !active; });
        });
        form.querySelectorAll('[data-weight-cell]').forEach((cell) => cell.classList.toggle('hidden', scoreSource.value !== 'ma_rate'));
    }
    scoreSource.addEventListener('change', syncScore);
    // 行を足したときも、評価係数の列の表示をそろえる
    form.querySelectorAll('[data-add-row]').forEach((button) => button.addEventListener('click', syncScore));
    syncScore();

    updateBudget();
}
