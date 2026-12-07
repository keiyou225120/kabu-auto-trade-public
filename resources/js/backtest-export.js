// 結果詳細の CSV 出力（docs/03 §11）
// 「CSV を作成」でジョブを始め、3 秒ごとに進み具合を確かめて、できたらダウンロードのボタンを出す

const POLL_INTERVAL_MS = 3000;
const box = document.querySelector('[data-export]');

if (box) {
    const button = box.querySelector('[data-export-button]');
    const download = box.querySelector('[data-export-download]');
    const statusText = box.querySelector('[data-export-status]');
    const warning = box.querySelector('[data-export-warning]');
    const numberFormat = new Intl.NumberFormat('ja-JP');
    let timer = null;

    function render(export_, message) {
        clearTimeout(timer);
        button.disabled = false;
        download.classList.add('hidden');
        warning.classList.add('hidden');

        if (message) {
            statusText.textContent = message;
        }
        if (!export_) {
            return;
        }

        if (export_.is_active) {
            button.disabled = true;
            const progress = export_.total_days > 0 ? `（${numberFormat.format(export_.processed_days)} ／ ${numberFormat.format(export_.total_days)} 日）` : '';
            statusText.textContent = export_.status === 'queued'
                ? 'CSV の作成を待っています…（キューワーカーが起動している必要があります）'
                : `CSV を作成しています…${progress}`;
            timer = setTimeout(poll, POLL_INTERVAL_MS);
            return;
        }

        if (export_.status === 'completed') {
            button.textContent = 'CSV を作り直す';
            download.href = export_.download_url;
            download.classList.remove('hidden');
            statusText.textContent = `${export_.finished_at} に作成（${numberFormat.format(export_.row_count)} 行）`;
            if (export_.mismatch) {
                warning.textContent = '計算し直した買いが、保存済みの売買と一致しませんでした。株価データが実行時と変わっている可能性があります（売りの情報が空欄の行があります）。';
                warning.classList.remove('hidden');
            }
        } else if (export_.status === 'failed') {
            statusText.textContent = `CSV を作成できませんでした：${export_.error_message ?? ''}`;
        }
    }

    async function request(url, method = 'GET') {
        const response = await fetch(url, {
            method,
            headers: {
                Accept: 'application/json',
                // POST には CSRF トークンが必要。共通レイアウトの <meta name="csrf-token"> から読む
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
        });
        const body = await response.json();
        return { export_: body.export, message: response.ok ? null : body.message };
    }

    async function poll() {
        try {
            const { export_, message } = await request(box.dataset.statusUrl);
            render(export_, message);
        } catch {
            statusText.textContent = '状況を取得できません。再試行しています…';
            timer = setTimeout(poll, POLL_INTERVAL_MS);
        }
    }

    button.addEventListener('click', async () => {
        button.disabled = true;
        try {
            const { export_, message } = await request(box.dataset.startUrl, 'POST');
            render(export_, message);
        } catch {
            button.disabled = false;
            statusText.textContent = 'サーバーに接続できませんでした。時間をおいて再度お試しください';
        }
    });

    poll();
}
