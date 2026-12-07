// バックテスト実行画面（docs/04 §7）
//  - 条件を選ぶと「選べる期間」を案内し、開始日・終了日の初期値を入れる
//  - 実行中は状況を 3 秒ごとにポーリングし、完了したら「結果を見る」を出す
//  - 中止ボタン（確認モーダル付き）

const POLL_INTERVAL_MS = 3000;

const form = document.querySelector('[data-backtest-form]');

if (form) {
    const ranges = JSON.parse(document.getElementById('backtest-ranges').textContent);
    let status = JSON.parse(document.getElementById('backtest-run-status').textContent);

    const select = form.querySelector('[data-condition-select]');
    const startInput = form.querySelector('[data-start-date]');
    const endInput = form.querySelector('[data-end-date]');
    const hint = form.querySelector('[data-range-hint]');
    const runButton = form.querySelector('[data-run-button]');
    const panel = document.querySelector('[data-run-panel]');
    const cancelButton = panel.querySelector('[data-cancel-button]');
    const cancelModal = document.getElementById('cancel-modal');
    const numberFormat = new Intl.NumberFormat('ja-JP');
    const slash = (date) => date.replaceAll('-', '/');
    let timer = null;

    // ---- 選べる期間の案内 ----
    function updateRange() {
        const range = ranges[select.value];
        if (!select.value) {
            hint.textContent = '売買ルールを選ぶと、選択できる期間を表示します。';
            return;
        }
        if (!range) {
            hint.textContent = '選択できる期間がありません。ダッシュボードで株価データを取得してください。';
            return;
        }
        const maxPeriod = range.lookback - 1;
        hint.textContent = `選択できる期間：${slash(range.earliest_start)}〜${slash(range.latest_end)}（${maxPeriod} 日 MA の計算に必要な分を除く）`;
        startInput.min = endInput.min = range.earliest_start;
        startInput.max = endInput.max = range.latest_end;
        // 未入力なら、選べる期間いっぱいを初期値にする
        if (!startInput.value) startInput.value = range.earliest_start;
        if (!endInput.value) endInput.value = range.latest_end;
    }

    select.addEventListener('change', () => {
        startInput.value = '';
        endInput.value = '';
        updateRange();
    });
    updateRange();

    // ---- 実行状況 ----
    const show = (selector, visible) => panel.querySelector(selector).classList.toggle('hidden', !visible);

    function render(next) {
        status = next;
        if (!status) {
            return;
        }
        panel.classList.remove('hidden');
        panel.querySelectorAll('[data-run-field]').forEach((el) => {
            el.textContent = status[el.dataset.runField] ?? '';
        });

        const badge = document.getElementById('run-status-badge');
        badge.dataset.status = status.status;
        badge.textContent = status.status_label;

        const percent = status.total_days > 0 ? Math.round((status.processed_days / status.total_days) * 100) : 0;
        panel.querySelector('[data-progress-bar]').style.width = `${status.status === 'completed' ? 100 : percent}%`;
        panel.querySelector('[data-progress-text]').textContent = status.total_days > 0
            ? `${numberFormat.format(status.processed_days)} ／ ${numberFormat.format(status.total_days)} 日`
            : (status.status === 'queued' ? '開始を待っています…' : '');

        show('[data-waiting-note]', status.waiting_too_long);
        show('[data-cancel-note]', status.is_active && status.cancel_requested);
        const error = panel.querySelector('[data-error-text]');
        error.textContent = status.error_message ? `エラー：${status.error_message}` : '';
        show('[data-error-text]', !!status.error_message);

        const link = panel.querySelector('[data-result-link]');
        link.href = status.result_url ?? '#';
        link.classList.toggle('hidden', !status.result_url);
        link.classList.toggle('inline-block', !!status.result_url);

        cancelButton.classList.toggle('hidden', !status.is_active);
        cancelButton.disabled = status.cancel_requested;
        runButton.disabled = status.is_active || runButton.dataset.blocked === 'true';
        form.querySelector('[data-active-note]').classList.toggle('hidden', !status.is_active);

        if (status.is_active) {
            schedule();
        }
    }

    function schedule() {
        clearTimeout(timer);
        timer = setTimeout(poll, POLL_INTERVAL_MS);
    }

    async function poll() {
        try {
            const response = await fetch(status.status_url, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error(String(response.status));
            show('[data-poll-error]', false);
            render(await response.json());
        } catch {
            // Docker の一時停止などで届かなくても続ける
            show('[data-poll-error]', true);
            schedule();
        }
    }

    // ---- 中止 ----
    cancelButton.addEventListener('click', () => {
        cancelModal.returnValue = '';
        cancelModal.showModal();
    });

    cancelModal.addEventListener('close', async () => {
        if (cancelModal.returnValue !== 'confirm') {
            return;
        }
        cancelButton.disabled = true;
        try {
            const response = await fetch(status.cancel_url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    // POST には CSRF トークンが必要。共通レイアウトの <meta name="csrf-token"> から読む
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
            });
            render(await response.json());
        } catch {
            show('[data-poll-error]', true);
            schedule();
        }
    });

    // 二重送信を防ぐ
    form.addEventListener('submit', () => {
        runButton.disabled = true;
    });

    runButton.dataset.blocked = String(runButton.disabled && !(status?.is_active));
    render(status);
}

// ---- 対象（市場か銘柄セット）：選んでいない側の入力を使えなくする ----
const targetBox = document.querySelector('[data-target]');
if (targetBox) {
    const sync = () => {
        const type = targetBox.querySelector('[data-target-type]:checked')?.value;
        targetBox.querySelectorAll('[data-target-market]').forEach((el) => (el.disabled = type !== 'markets'));
        const set = targetBox.querySelector('[data-target-set]');
        if (set.options.length > 0 && set.options[0].value !== '') set.disabled = type !== 'set';
    };
    targetBox.addEventListener('change', sync);
    sync();
}
