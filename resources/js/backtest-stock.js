// 個別銘柄チャート（docs/04 §10）
// ローソク足（調整後）・出来高・買い MA の線・売買マーカーを TradingView Lightweight Charts で描く。

import {
    CandlestickSeries, createChart, createSeriesMarkers, HistogramSeries, LineSeries,
} from 'lightweight-charts';

const dataElement = document.getElementById('stock-chart-data');
const container = document.getElementById('stock-chart');

if (dataElement && container) {
    const data = JSON.parse(dataElement.textContent);
    const tooltip = document.getElementById('stock-tooltip');

    const chart = createChart(container, {
        autoSize: true,
        layout: { textColor: '#334155', background: { color: '#ffffff' } },
        grid: { vertLines: { color: '#f1f5f9' }, horzLines: { color: '#f1f5f9' } },
        rightPriceScale: { scaleMargins: { top: 0.05, bottom: 0.25 } },
        timeScale: { borderColor: '#e2e8f0' },
        localization: { dateFormat: 'yyyy/MM/dd' },
    });

    // ローソク足。日本の慣習に合わせ、陽線を赤・陰線を青にする。遡り期間は薄く表示する
    const up = '#dc2626';
    const down = '#1d4ed8';
    const faded = (color) => `${color}55`;
    const candles = chart.addSeries(CandlestickSeries, {
        upColor: up, downColor: down, borderUpColor: up, borderDownColor: down, wickUpColor: up, wickDownColor: down,
    });
    candles.setData(data.candles.map((c) => {
        const point = { time: c.time, open: c.open, high: c.high, low: c.low, close: c.close };
        if (c.lookback) {
            const color = faded(c.close >= c.open ? up : down);
            Object.assign(point, { color, borderColor: color, wickColor: color });
        }
        return point;
    }));

    // 出来高（下の 20% に重ねる）
    const volume = chart.addSeries(HistogramSeries, { priceScaleId: 'volume', priceFormat: { type: 'volume' } });
    chart.priceScale('volume').applyOptions({ scaleMargins: { top: 0.8, bottom: 0 } });
    volume.setData(data.volumes.map((v) => ({ time: v.time, value: v.value, color: v.lookback ? '#cbd5e155' : '#cbd5e1' })));

    // 買い MA の線。チェックボックスで表示を切り替える
    const palette = ['#f59e0b', '#10b981', '#8b5cf6', '#ec4899', '#0ea5e9'];
    const toggles = document.querySelector('[data-ma-toggles]');
    Object.entries(data.maLines).forEach(([period, points], i) => {
        const color = palette[i % palette.length];
        const line = chart.addSeries(LineSeries, { color, lineWidth: 2, priceLineVisible: false, lastValueVisible: false });
        line.setData(points);

        const label = document.createElement('label');
        label.className = 'flex items-center gap-1.5';
        label.innerHTML = `<input type="checkbox" checked class="h-4 w-4"><span style="color:${color}" class="font-medium"></span>`;
        label.querySelector('span').textContent = `MA${period}`;
        label.querySelector('input').addEventListener('change', (e) => line.applyOptions({ visible: e.target.checked }));
        toggles.appendChild(label);
    });

    // 売買マーカー（約定日の位置）
    const style = {
        buy: { position: 'belowBar', shape: 'arrowUp', color: up, text: '買' },
        sell: { position: 'aboveBar', shape: 'arrowDown', color: down, text: '売' },
        delist: { position: 'aboveBar', shape: 'circle', color: '#0f172a', text: '廃止' },
    };
    createSeriesMarkers(candles, data.markers.map((m) => ({ time: m.time, ...style[m.side] })));

    // 最初は全期間が見えるようにする
    chart.timeScale().fitContent();

    // 結果詳細で見ていた日（?date=）に青い縦の点線を引く。拡大・移動・大きさの変更のたびに位置を合わせ直す
    const markDate = container.dataset.markDate;
    const markLine = document.querySelector('[data-mark-line]');
    if (markDate && markLine) {
        const place = () => {
            const x = chart.timeScale().timeToCoordinate(markDate);
            markLine.classList.toggle('hidden', x === null);
            if (x !== null) {
                markLine.style.left = `${x}px`;
            }
        };
        chart.timeScale().subscribeVisibleLogicalRangeChange(place);
        chart.timeScale().subscribeSizeChange(place);
        place();
    }

    // マーカーのある日にカーソルを合わせると、その日の売買内容を表示する（タップでも同じ）
    const markersByDate = {};
    data.markers.forEach((m) => (markersByDate[m.time] ??= []).push(m));

    chart.subscribeCrosshairMove((param) => {
        const items = param.time ? markersByDate[param.time] : null;
        if (!items) {
            tooltip.classList.add('hidden');
            return;
        }
        tooltip.replaceChildren(...items.map((m) => {
            const block = document.createElement('div');
            block.className = 'mb-2 last:mb-0';
            const lines = [
                `${m.time.replaceAll('-', '/')}　${m.label}${m.no ? `（No.${m.no}）` : ''}`,
                `約定価格 ${m.price} 円 × ${m.quantity} 株`,
                `判断日 ${m.decision_date}`,
                m.reason,
            ];
            lines.forEach((text, i) => {
                const p = document.createElement('p');
                p.textContent = text; // textContent なので理由の文字が HTML として解釈されない
                if (i === 0) p.className = 'font-bold text-slate-900';
                block.appendChild(p);
            });
            return block;
        }));
        tooltip.classList.remove('hidden');
    });

    // マーカーのある日をクリック（タップ）すると、結果詳細のその日の「日ごとの様子」を開く。
    // タップでは内容の表示と区別できないので、2 回目のタップ（内容が出ている日をもう一度）で開く
    let shown = null;
    chart.subscribeClick((param) => {
        const items = param.time ? markersByDate[param.time] : null;
        if (!items) {
            shown = null;
            return;
        }
        const touch = window.matchMedia('(pointer: coarse)').matches;
        if (!touch || shown === param.time) {
            window.location.href = items[0].day_url;
        }
        shown = param.time;
    });
}
