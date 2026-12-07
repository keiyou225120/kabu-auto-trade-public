// 銘柄セットの画面（docs/04 §17）
//  - 登録：全銘柄の表の絞り込み・並べ替え・選択、無作為に選んで足す（サーバーで選ぶ）、期間中の上昇率（サーバーで計算）
//    表に描くのは絞り込んだ結果の先頭 200 行ずつ（「もっと表示」で増やす）。選ぶ操作は絞り込んだ結果すべてが対象
//  - 詳細：削除の確認モーダル

const numberFormat = new Intl.NumberFormat('ja-JP');
const csrf = document.querySelector('meta[name="csrf-token"]').content;

// ---- 詳細：削除 ----
const deleteForm = document.querySelector('[data-confirm-delete]');
const deleteModal = document.getElementById('set-delete-modal');
if (deleteForm && deleteModal) {
    deleteForm.querySelector('[data-open-delete]').addEventListener('click', () => {
        deleteModal.returnValue = '';
        deleteModal.showModal();
    });
    deleteModal.addEventListener('close', () => {
        if (deleteModal.returnValue === 'confirm') deleteForm.submit();
    });
}

// ---- 登録 ----
const root = document.querySelector('[data-stock-set-form]');
const dataElement = document.getElementById('stock-set-data');

if (root && dataElement) {
    const data = JSON.parse(dataElement.textContent);
    const stocks = data.stocks.map((s) => ({ ...s, search: s.name.normalize('NFKC').toLowerCase() }));
    const selected = new Set(data.selected);
    const rates = {}; // 銘柄コード => 期間中の上昇率（%）。「計算する」を押すまでは空
    let hasRates = false;
    let sortKey = 'code';
    let sortAsc = true;
    let shown = []; // 絞り込んだ結果（並べ替え済み）。表に描くのはこのうち先頭の limit 件だけ
    const RENDER_STEP = 200; // 一度に表に描く行数（全件を描くと、絞り込みのたびに画面がもたつくため）
    let limit = RENDER_STEP;
    let randomCodes = new Set(); // 無作為に選んだ銘柄。手で足した銘柄と区別して、保存のときに種と件数を記録する
    let randomSeed = null;
    let steps = []; // 選ぶ操作の記録（{ label, codes }）。保存のときに、絞り込みの条件と一緒にメモへ書き足す

    const q = (selector) => root.querySelector(selector);
    const qa = (selector) => [...root.querySelectorAll(selector)];
    const numberOrNull = (el) => (el.value === '' ? null : Number(el.value));
    const methodInput = q('[data-method]');
    const seedInput = q('[data-seed]');

    // 保存する作り方：無作為に選んでいなければ manual、無作為に選んだ銘柄だけなら random、手で選んだ銘柄も混ざっていれば mixed
    function updateMethod() {
        const randomKept = [...randomCodes].filter((code) => selected.has(code)).length;
        if (randomSeed === null || randomKept === 0) {
            methodInput.value = 'manual';
            seedInput.value = '';
            q('[data-random-count]').value = '';
            return;
        }
        methodInput.value = randomKept === selected.size ? 'random' : 'mixed';
        seedInput.value = randomSeed;
        q('[data-random-count]').value = randomKept;
    }

    // 絞り込みの条件を 1 回だけ読む（銘柄ごとに画面の入力を読み直すと、4,000 件あまりで遅くなるため）
    function readFilters() {
        return {
            markets: new Set(qa('[data-filter-market]:checked').map((el) => el.value)),
            commons: new Set(qa('[data-filter-common]:checked').map((el) => el.value === '1')),
            sector: q('[data-filter-sector]').value,
            priceMin: numberOrNull(q('[data-filter-price-min]')),
            priceMax: numberOrNull(q('[data-filter-price-max]')),
            // 銘柄名は全角英数字（ＥＴＦ など）なので、全角・半角をそろえて（NFKC）比べる
            text: q('[data-filter-text]').value.trim().normalize('NFKC').toLowerCase(),
            rateMin: numberOrNull(q('[data-filter-return-min]')),
            rateMax: numberOrNull(q('[data-filter-return-max]')),
            onlySelected: q('[data-only-selected]').checked,
        };
    }

    // いまの絞り込み・並べ替えを、メモに残す文にする（例：市場＝プライム、種類＝普通株、並び＝期間中の上昇率の低い順）
    function describe(f, withSort = false) {
        const parts = [];
        const allMarkets = qa('[data-filter-market]').length;
        if (f.markets.size < allMarkets) parts.push(`市場＝${[...f.markets].map((m) => data.markets[m] ?? m).join('・')}`);
        if (f.commons.size < 2) parts.push(`種類＝${f.commons.has(true) ? '普通株' : '普通株以外'}`);
        if (f.sector !== '') parts.push(`業種＝${data.sectors[f.sector]}`);
        if (f.priceMin !== null || f.priceMax !== null) parts.push(`終値＝${f.priceMin ?? ''}〜${f.priceMax ?? ''}円`);
        if (f.text !== '') parts.push(`検索＝${f.text}`);
        if (hasRates) {
            const range = `${q('[data-return-from]').value.replaceAll('-', '/')}〜${q('[data-return-to]').value.replaceAll('-', '/')}`;
            if (f.rateMin !== null || f.rateMax !== null) parts.push(`期間中の上昇率（${range}）＝${f.rateMin ?? ''}〜${f.rateMax ?? ''}%`);
            if (withSort && sortKey === 'rate') parts.push(`並び＝期間中の上昇率（${range}）の${sortAsc ? '低い' : '高い'}順`);
        }
        if (withSort && sortKey !== 'rate') {
            const names = { code: 'コード', name: '名前', market: '市場', common: '種類', sector: '業種', close: '最新の終値' };
            parts.push(`並び＝${names[sortKey]}の${sortAsc ? '昇順' : '降順'}`);
        }
        return parts.length === 0 ? '絞り込みなし（全銘柄）' : parts.join('、');
    }

    function record(label, codes) {
        if (codes.length > 0) steps.push({ label, codes: new Set(codes) });
    }

    // 保存のときにメモへ書き足す「作り方の記録」
    function history() {
        const lines = steps
            .map((step) => ({ ...step, kept: [...step.codes].filter((code) => selected.has(code)).length }))
            .filter((step) => step.kept > 0)
            .map((step) => `・${step.label}：${step.kept} 件`);
        const byStep = new Set(steps.flatMap((step) => [...step.codes]));
        const manual = [...selected].filter((code) => !byStep.has(code)).sort();
        if (manual.length > 0) {
            const names = manual.slice(0, 20).map((code) => `${code.slice(0, 4)} ${stocks.find((s) => s.code === code)?.name ?? ''}`);
            lines.push(`・手で選んだ：${manual.length} 件（${names.join('、')}${manual.length > 20 ? ' ほか' : ''}）`);
        }
        return lines.join('\n');
    }

    function matches(stock, f) {
        if (f.onlySelected && !selected.has(stock.code)) return false;
        if (!f.markets.has(stock.market)) return false;
        if (!f.commons.has(stock.common)) return false;
        if (f.sector !== '' && stock.sector !== f.sector) return false;
        if (f.priceMin !== null && !(stock.close >= f.priceMin)) return false;
        if (f.priceMax !== null && !(stock.close !== null && stock.close <= f.priceMax)) return false;
        if (f.text !== '' && !stock.code.startsWith(f.text) && !stock.search.includes(f.text)) return false;
        if (hasRates && f.rateMin !== null && !(rates[stock.code] >= f.rateMin)) return false;
        if (hasRates && f.rateMax !== null && !(rates[stock.code] !== undefined && rates[stock.code] <= f.rateMax)) return false;
        return true;
    }

    function value(stock, key) {
        if (key === 'rate') return rates[stock.code] ?? null;
        if (key === 'common') return stock.common ? 0 : 1;
        return stock[key];
    }

    function render(resetLimit = true) {
        if (resetLimit) limit = RENDER_STEP;
        const filters = readFilters();
        shown = stocks.filter((stock) => matches(stock, filters));
        shown.sort((a, b) => {
            const x = value(a, sortKey);
            const y = value(b, sortKey);
            if (x === y) return a.code < b.code ? -1 : 1;
            if (x === null) return 1; // 値のない銘柄は最後
            if (y === null) return -1;
            return (x < y ? -1 : 1) * (sortAsc ? 1 : -1);
        });
        const escape = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
        q('[data-rows]').innerHTML = shown.slice(0, limit).map((s) => `
            <tr>
                <td class="px-2 py-1"><input type="checkbox" class="h-4 w-4" data-code="${s.code}" ${selected.has(s.code) ? 'checked' : ''}></td>
                <td class="px-2 py-1">${s.code.slice(0, 4)}</td>
                <td class="px-2 py-1">${escape(s.name)}</td>
                <td class="px-2 py-1 whitespace-nowrap">${escape(data.markets[s.market] ?? s.market ?? '')}</td>
                <td class="px-2 py-1 whitespace-nowrap">${s.common ? '普通株' : '普通株以外'}</td>
                <td class="px-2 py-1 whitespace-nowrap">${escape(data.sectors[s.sector] ?? '')}</td>
                <td class="px-2 py-1 text-right">${s.close === null ? '' : numberFormat.format(s.close)}</td>
                <td class="px-2 py-1 text-right ${hasRates ? '' : 'hidden'}">${rates[s.code] === undefined ? '' : `${rates[s.code] > 0 ? '+' : ''}${rates[s.code].toFixed(2)}%`}</td>
            </tr>`).join('');
        const more = q('[data-show-more]');
        more.classList.toggle('hidden', shown.length <= limit);
        more.textContent = `もっと表示（残り ${numberFormat.format(shown.length - limit)} 件）`;
        updateCounts();
    }

    function updateCounts() {
        q('[data-count-shown]').textContent = numberFormat.format(shown.length);
        qa('[data-count-selected]').forEach((el) => (el.textContent = numberFormat.format(selected.size)));
        q('[data-codes]').value = [...selected].sort().join(',');
        updateMethod();
    }

    q('[data-show-more]').addEventListener('click', () => {
        limit += RENDER_STEP;
        render(false);
    });

    // 絞り込みの入力が変わったら表を作り直す
    root.addEventListener('input', (event) => {
        if (event.target.closest('[data-filter-market], [data-filter-common], [data-filter-sector], [data-filter-price-min], [data-filter-price-max], [data-filter-text], [data-filter-return-min], [data-filter-return-max], [data-only-selected]')) {
            render();
        }
    });

    // 表のチェックボックス
    q('[data-rows]').addEventListener('change', (event) => {
        const code = event.target.dataset.code;
        if (!code) return;
        event.target.checked ? selected.add(code) : selected.delete(code);
        updateCounts();
    });

    // 並べ替え：同じ見出しをもう一度押すと逆順
    qa('[data-sort]').forEach((button) => button.addEventListener('click', () => {
        sortAsc = sortKey === button.dataset.sort ? !sortAsc : true;
        sortKey = button.dataset.sort;
        render();
    }));

    q('[data-select-shown]').addEventListener('click', () => {
        const added = shown.filter((s) => !selected.has(s.code)).map((s) => s.code);
        added.forEach((code) => selected.add(code));
        record(`表示中をすべて（${describe(readFilters())}）`, added);
        render();
    });
    q('[data-select-none]').addEventListener('click', () => {
        selected.clear();
        randomCodes = new Set();
        randomSeed = null;
        steps = [];
        render();
    });

    // 表示順（並べ替えた順）に上から、まだ選んでいない銘柄を○件足す（例：期間中の上昇率の低い順に 100 件）
    q('[data-top]').addEventListener('click', () => {
        const count = Number(q('[data-top-count]').value);
        const status = q('[data-pick-status]');
        if (!(count >= 1)) {
            status.textContent = '件数を 1 以上で入れてください';
            return;
        }
        const added = shown.filter((s) => !selected.has(s.code)).slice(0, count);
        added.forEach((s) => selected.add(s.code));
        record(`上から ${count} 件（${describe(readFilters(), true)}）`, added.map((s) => s.code));
        status.textContent = `表示順に上から ${numberFormat.format(added.length)} 件を足しました`;
        render(false);
    });

    // 表示中（まだ選んでいない銘柄）から○件を無作為に選び、今の選択に足す。
    // 無作為に選ぶのは 1 つのセットにつき 1 回：もう一度押すと、前に無作為に選んだ分を外してから選び直す
    q('[data-pick]').addEventListener('click', async () => {
        const status = q('[data-pick-status]');
        const count = Number(q('[data-pick-count]').value);
        randomCodes.forEach((code) => selected.delete(code));
        steps = steps.filter((step) => !step.random); // 無作為は 1 回だけなので、前の記録も消す
        const candidates = shown.filter((s) => !selected.has(s.code)).map((s) => s.code);
        if (!(count >= 1) || candidates.length === 0) {
            status.textContent = '件数を 1 以上で入れ、選ばれていない銘柄が表示されている状態で押してください';
            render(false);
            return;
        }
        const seedField = q('[data-pick-seed]');
        const response = await fetch(data.pickUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({ codes: candidates, count, seed: seedField.value === '' ? null : Number(seedField.value) }),
        });
        if (!response.ok) {
            status.textContent = '選べませんでした。件数と種を確かめてください';
            return;
        }
        const result = await response.json();
        randomCodes = new Set(result.codes);
        randomSeed = result.seed;
        result.codes.forEach((code) => selected.add(code));
        record(`無作為に ${count} 件、種 ${result.seed}（${describe(readFilters())}、まだ選んでいない銘柄から）`, result.codes);
        steps[steps.length - 1].random = true;
        seedField.value = result.seed;
        status.textContent = `表示中の選ばれていない ${numberFormat.format(candidates.length)} 件から ${numberFormat.format(result.codes.length)} 件を無作為に選び、選択に足しました（種 ${result.seed}）。特定の銘柄は、前でも後でもチェックで足せます`;
        render(false);
    });

    // 期間中の上昇率を計算して列と絞り込みを出す
    q('[data-return-load]').addEventListener('click', async () => {
        const status = q('[data-return-status]');
        const from = q('[data-return-from]').value;
        const to = q('[data-return-to]').value;
        if (!from || !to || from >= to) {
            status.textContent = '開始日と終了日を入れてください（開始日 ＜ 終了日）';
            return;
        }
        status.textContent = '計算中…';
        const response = await fetch(`${data.returnsUrl}?from=${from}&to=${to}`, { headers: { Accept: 'application/json' } });
        if (!response.ok) {
            status.textContent = '計算できませんでした';
            return;
        }
        Object.keys(rates).forEach((code) => delete rates[code]);
        Object.assign(rates, (await response.json()).rates);
        hasRates = true;
        q('[data-return-col]').classList.remove('hidden');
        q('[data-return-filter]').classList.replace('hidden', 'flex');
        status.textContent = `${from.replaceAll('-', '/')}〜${to.replaceAll('-', '/')} の上昇率（調整後の終値）。${numberFormat.format(Object.keys(rates).length)} 銘柄`;
        render();
    });

    // K 組に分けるときは、上の「種」の欄の値を使う（空欄ならサーバーで決める）
    q('[data-save-form]').addEventListener('submit', () => {
        updateCounts();
        q('[data-history]').value = history();
        if (root.querySelector('input[name="save_as"]:checked')?.value === 'split') {
            seedInput.value = q('[data-pick-seed]').value;
        }
    });

    render();
}
