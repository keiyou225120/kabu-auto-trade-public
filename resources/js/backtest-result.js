// バックテスト結果詳細（docs/04 §9）
//  - 累積損益の折れ線グラフ（Chart.js）。「累積損益（確定＋評価）」と「確定損益」の 2 本を重ね、2 本の差がその日の含み損益になる
//    ホバー／タップでその日の値とイベント件数、クリックで「日ごとの様子」をその日に切り替える
//  - 日ごとの様子：サーバーが作った HTML の断片（backtests/_day.blade.php）を読み込んで差し替える。開いたときは最終日
//  売買イベント一覧の絞り込み・並び替え・ページ分けは、件数が多いのでサーバー側で行う（このファイルでは扱わない）

import {
    CategoryScale, Chart, Filler, Legend, LinearScale, LineController, LineElement, PointElement, Tooltip,
} from 'chart.js';

// 使う部品だけを登録する（ファイルサイズを小さくするため）
Chart.register(CategoryScale, LinearScale, LineController, LineElement, PointElement, Tooltip, Filler, Legend);

const yen = new Intl.NumberFormat('ja-JP');
const signedYen = (value) => `${value > 0 ? '+' : value < 0 ? '−' : ''}${yen.format(Math.abs(value))} 円`;

const dataElement = document.getElementById('pnl-data');

let chart = null;
let days = [];
let selectedDate = null; // 下の表に表示している日。グラフに縦線と点で示す

// 表示中の日に縦の点線と、累積損益の線の上に丸い印を描く（Chart.js のプラグイン）
const selectedDayMarker = {
    id: 'selectedDayMarker',
    afterDatasetsDraw(c) {
        const index = days.findIndex((d) => d.date === selectedDate);
        if (index < 0) {
            return;
        }
        const point = c.getDatasetMeta(0).data[index];
        if (!point) {
            return;
        }
        const { ctx, chartArea } = c;
        ctx.save();
        ctx.strokeStyle = '#2563eb';
        ctx.lineWidth = 1.5;
        ctx.setLineDash([4, 3]);
        ctx.beginPath();
        ctx.moveTo(point.x, chartArea.top);
        ctx.lineTo(point.x, chartArea.bottom);
        ctx.stroke();
        ctx.setLineDash([]);
        ctx.fillStyle = '#2563eb';
        ctx.beginPath();
        ctx.arc(point.x, point.y, 5, 0, Math.PI * 2);
        ctx.fill();
        ctx.restore();
    },
};

if (dataElement) {
    days = JSON.parse(dataElement.textContent);
    // ---- 累積損益グラフ ----
    const canvas = document.getElementById('pnl-chart');
    chart = new Chart(canvas, {
        plugins: [selectedDayMarker],
        type: 'line',
        data: {
            labels: days.map((d) => d.date),
            datasets: [{
                label: '累積損益（確定＋評価）',
                data: days.map((d) => d.cumulative),
                borderColor: '#0f172a',
                borderWidth: 2,
                pointRadius: days.length > 120 ? 0 : 2,
                pointHitRadius: 8,
                tension: 0,
                // 0 円より上を赤、下を青で塗る（損益の色分けを画面全体でそろえる）
                fill: { target: 'origin', above: 'rgba(220, 38, 38, 0.08)', below: 'rgba(29, 78, 216, 0.08)' },
            }, {
                // 売却で確定した損益だけの累計。上の線との差が、その日に持っている株の含み損益
                label: '確定損益',
                data: days.map((d) => d.realized),
                borderColor: '#d97706',
                borderWidth: 2,
                borderDash: [6, 4],
                pointRadius: 0,
                pointHitRadius: 8,
                tension: 0,
                fill: false,
            }],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false }, // 線の近くならどこでも、その日の値を出す（タップでも選びやすい）
            scales: {
                x: { ticks: { maxTicksLimit: 10 } },
                y: {
                    ticks: { callback: (value) => `${yen.format(value)}` },
                    // 0 円の基準線を太くする
                    grid: { color: (ctx) => (ctx.tick.value === 0 ? '#64748b' : '#e2e8f0'), lineWidth: (ctx) => (ctx.tick.value === 0 ? 2 : 1) },
                },
            },
            plugins: {
                legend: { position: 'top', align: 'start', labels: { boxHeight: 2, usePointStyle: false } },
                tooltip: {
                    // 線が 2 本でも、その日の内容は 1 回だけ出す
                    filter: (item) => item.datasetIndex === 0,
                    callbacks: {
                        title: (items) => days[items[0].dataIndex].date.replaceAll('-', '/'),
                        label: (item) => {
                            const day = days[item.dataIndex];
                            return [
                                `累積損益（確定＋評価）：${signedYen(day.cumulative)}`,
                                `確定損益：${signedYen(day.realized)}`,
                                `含み損益（差）：${signedYen(day.cumulative - day.realized)}`,
                                `日次損益（前日からの増減）：${signedYen(day.daily)}`,
                                `売買イベント：${day.events} 件`,
                            ];
                        },
                    },
                },
            },
            onClick: (event, elements, chart) => {
                const points = chart.getElementsAtEventForMode(event, 'index', { intersect: false }, false);
                if (points.length > 0) {
                    loadDay(days[points[0].index].date, { scroll: true });
                }
            },
        },
    });
}

// ---- 日ごとの様子 ----
const dayContainer = document.querySelector('[data-day-container]');

async function loadDay(date, { all = false, scroll = false } = {}) {
    if (!dayContainer || !date) {
        return;
    }
    const url = new URL(dayContainer.dataset.url.replace('__DATE__', date), window.location.origin);
    if (all) {
        url.searchParams.set('all', '1');
    }
    dayContainer.style.opacity = '0.5';
    try {
        const response = await fetch(url, { headers: { Accept: 'text/html' } });
        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }
        dayContainer.innerHTML = await response.text();
        // 期間外の日は近い営業日に寄せて返るので、実際に表示した日で印を付け直す
        selectedDate = dayContainer.querySelector('[data-day-panel]')?.dataset.date ?? date;
        chart?.update('none');
        if (scroll) {
            document.getElementById('day').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    } catch {
        dayContainer.innerHTML = '<p class="text-sm text-red-600">この日の様子を読み込めませんでした。少し待ってからもう一度選んでください。</p>';
    } finally {
        dayContainer.style.opacity = '';
    }
}

if (dayContainer) {
    // 前の日・次の日・すべて表示・日付の入力（中身は差し替わるので、外側で受ける）
    dayContainer.addEventListener('click', (event) => {
        const go = event.target.closest('[data-day-go]');
        if (go && go.dataset.dayGo) {
            loadDay(go.dataset.dayGo);
        }
        if (event.target.closest('[data-day-all]')) {
            loadDay(dayContainer.querySelector('[data-day-panel]').dataset.date, { all: true });
        }
    });
    dayContainer.addEventListener('change', (event) => {
        if (event.target.matches('[data-day-input]') && event.target.value) {
            loadDay(event.target.value);
        }
    });
    loadDay(dayContainer.dataset.initial);
}
