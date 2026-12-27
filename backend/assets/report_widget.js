// Draws every report card of the page (`[data-report-widget]`). A card gets its
// data inline (`script.report-widget-data`) or asks for it (`data-url`). Counters
// and lists are plain HTML; the rest is drawn with ECharts, which is downloaded
// only when a card needs it.

const PALETTE = ['#206bc4', '#2fb344', '#f76707', '#ae3ec9', '#d63939', '#4299e1', '#f59f00', '#74b816', '#d6336c', '#0ca678'];

function text(value, otherwise) {
    return value === null || value === undefined || value === '' ? otherwise : String(value);
}

function groupName(group) {
    if (group.isOthers) {
        return 'Otros';
    }
    return text(group.groupLabel ?? group.group, '(sin valor)');
}

/** The chart option that paints an item with its list value's own color, if it has one. */
function colorStyle(color) {
    return color ? { itemStyle: { color: color } } : {};
}

function seriesName(group) {
    return text(group.seriesLabel ?? group.series, '(sin valor)');
}

/** Short numbers for axes and tags: 1,2 M / 3,4 mil. Percent values are ratios (0.25 = 25 %). */
/** The format of one measure: its own, or the report's general one. */
function formatOf(result, alias) {
    return (result.formats && result.formats[alias]) || result.format;
}

export function formatNumber(value, format, short) {
    if (value === null || value === undefined) {
        return '—';
    }
    const number = Number(value);
    if (format === 'percent') {
        return new Intl.NumberFormat('es', { maximumFractionDigits: 1 }).format(number * 100) + ' %';
    }
    const prefix = format === 'currency' ? '$ ' : '';
    if (short && Math.abs(number) >= 1e6) {
        return prefix + new Intl.NumberFormat('es', { maximumFractionDigits: 1 }).format(number / 1e6) + ' M';
    }
    if (short && Math.abs(number) >= 1e4) {
        return prefix + new Intl.NumberFormat('es', { maximumFractionDigits: 1 }).format(number / 1e3) + ' mil';
    }
    const decimals = Number.isInteger(number) ? 0 : 2;
    return prefix + new Intl.NumberFormat('es', { maximumFractionDigits: decimals }).format(number);
}

function element(tag, className, content) {
    const node = document.createElement(tag);
    if (className) {
        node.className = className;
    }
    if (content !== undefined) {
        node.textContent = content;
    }
    return node;
}

function renderKpi(body, result) {
    // Centered, and as big as the panel allows (the sizes come from the container units in the stylesheet).
    const row = element('div', 'report-kpi-row');
    row.style.setProperty('--kpi-count', String(Math.max(1, result.measures.length)));
    result.measures.forEach(function (alias) {
        const column = element('div', 'report-kpi-item');
        column.append(
            element('div', 'report-kpi-label text-secondary', alias),
            element('div', 'report-kpi-value', formatNumber(result.totals[alias], formatOf(result, alias), false)),
        );
        row.append(column);
    });
    body.replaceChildren(row);
    const card = body.closest('.card');
    if (card) {
        card.classList.add('report-kpi');
    }
}

function renderList(body, result) {
    if (result.rows.length === 0) {
        body.replaceChildren(element('div', 'text-secondary', 'Sin registros.'));
        return;
    }
    const table = element('table', 'table table-vcenter table-sm mb-0');
    const head = element('tr');
    result.columns.forEach(function (column) {
        head.append(element('th', '', (result.columnLabels && result.columnLabels[column]) || column));
    });
    const thead = element('thead');
    thead.append(head);
    table.append(thead);
    const tbody = element('tbody');
    result.rows.forEach(function (row, rowIndex) {
        const tr = element('tr');
        result.columns.forEach(function (column, position) {
            const td = element('td', '', '');
            const value = text(row[column], '');
            const cellLink = result.cellLinks && result.cellLinks[rowIndex] && result.cellLinks[rowIndex][column];
            if (cellLink) {
                // A cell that points to another record (the one an activity entry is about).
                const link = element('a', '', value === '' ? '—' : value);
                link.href = cellLink;
                td.append(link);
            } else if (position === 0 && row.id && result.entity) {
                // The first column leads to the record, like in the entity's own list.
                const link = element('a', '', value === '' ? '—' : value);
                link.href = '/entities/' + encodeURIComponent(result.entity) + '/' + encodeURIComponent(row.id) + (result.recordLink === 'edit' ? '/edit' : '');
                td.append(link);
            } else {
                td.textContent = value;
            }
            tr.append(td);
        });
        tbody.append(tr);
    });
    table.append(tbody);
    const wrap = element('div', 'table-responsive');
    wrap.append(table);
    body.replaceChildren(wrap);
    if (result.total > result.rows.length) {
        body.append(element('div', 'text-secondary small mt-2', 'Mostrando ' + result.rows.length + ' de ' + result.total + '.'));
    }
}

/**
 * The series of a chart: one per measure, or one per value of the "series by"
 * field (and measure when there are several of them). Categories keep the order
 * in which the groups arrive, which the server already sorted.
 */
export function seriesOf(result) {
    const categories = [];
    const bySeries = new Map();
    const aliasOf = new Map();
    const several = result.measures.length > 1;

    result.groups.forEach(function (group) {
        const category = groupName(group);
        if (!categories.includes(category)) {
            categories.push(category);
        }
        result.measures.forEach(function (alias) {
            const name = group.series === null || group.series === undefined
                ? alias
                : (several ? seriesName(group) + ' · ' + alias : seriesName(group));
            if (!bySeries.has(name)) {
                bySeries.set(name, new Map());
                aliasOf.set(name, alias);
            }
            bySeries.get(name).set(category, group.values[alias]);
        });
    });

    return {
        categories: categories,
        series: Array.from(bySeries, function ([name, values]) {
            return { name: name, alias: aliasOf.get(name), values: categories.map(function (category) { return values.has(category) ? values.get(category) : null; }) };
        }),
    };
}

function themeColors() {
    const styles = getComputedStyle(document.documentElement);
    return {
        text: styles.getPropertyValue('--tblr-body-color').trim() || '#495057',
        muted: styles.getPropertyValue('--tblr-secondary').trim() || '#6c7a91',
        line: styles.getPropertyValue('--tblr-border-color').trim() || '#e6e7e9',
    };
}

/** The ECharts option for an aggregate result. */
export function buildOption(result, colors) {
    const { categories, series } = seriesOf(result);
    const format = formatOf(result, result.measures[0]);
    const tooltipValue = function (value) { return formatNumber(value, format, false); };
    const tooltipOf = function (alias) {
        const own = formatOf(result, alias);
        return { valueFormatter: function (value) { return formatNumber(value, own, false); } };
    };
    const base = {
        color: PALETTE,
        textStyle: { color: colors.text },
        legend: { type: 'scroll', bottom: 0, textStyle: { color: colors.text }, tooltip: { show: true } },
    };
    // A small card has no room for labels around the chart: the legend and the
    // tooltip already name everything.
    const narrow = colors.width !== undefined && colors.width < 440;
    if (narrow) {
        Object.assign(base.legend, { itemWidth: 10, itemHeight: 10, itemGap: 8 });
    }
    // Room for each category's name on the axis; when it is tight they are tilted.
    const room = narrow ? Math.floor((colors.width - 60) / Math.max(1, categories.length)) : 90;

    if (result.chart === 'pie') {
        const first = result.measures[0];
        return Object.assign(base, {
            tooltip: { trigger: 'item', valueFormatter: tooltipValue },
            series: [{
                type: 'pie',
                radius: narrow ? ['45%', '75%'] : ['40%', '68%'],
                center: ['50%', '45%'],
                label: { show: !narrow, color: colors.text, formatter: '{b}', overflow: 'truncate', width: 90 },
                labelLine: { show: !narrow },
                data: result.groups.map(function (group) {
                    return Object.assign({ name: groupName(group), value: group.values[first] ?? 0 }, colorStyle(group.groupColor));
                }),
            }],
        });
    }

    if (result.chart === 'radar') {
        const peaks = categories.map(function (_, index) {
            return Math.max(1, ...series.map(function (s) { return Number(s.values[index]) || 0; }));
        });
        return Object.assign(base, {
            tooltip: { valueFormatter: tooltipValue },
            radar: {
                indicator: categories.map(function (name, index) { return { name: name, max: peaks[index] * 1.1 }; }),
                axisName: { color: colors.text },
                splitLine: { lineStyle: { color: colors.line } },
            },
            series: [{
                type: 'radar',
                data: series.map(function (s) { return { name: s.name, value: s.values.map(function (v) { return v ?? 0; }) }; }),
            }],
        });
    }

    const kind = result.chart === 'line' ? 'line' : 'bar';
    const stacked = result.chart === 'stackedBar';
    return Object.assign(base, {
        tooltip: { trigger: 'axis', valueFormatter: tooltipValue, axisPointer: { type: kind === 'line' ? 'line' : 'shadow' } },
        grid: { left: 8, right: 16, top: 16, bottom: series.length > 1 ? 40 : 8, containLabel: true },
        xAxis: {
            type: 'category',
            data: categories,
            axisLabel: {
                color: colors.muted,
                interval: 0,
                rotate: categories.length > 8 || room < 90 ? 30 : 0,
                width: 90,
                overflow: 'truncate',
            },
            axisLine: { lineStyle: { color: colors.line } },
        },
        yAxis: {
            type: 'value',
            // Counts have no halves.
            minInterval: series.every(function (s) { return s.values.every(function (v) { return v === null || Number.isInteger(Number(v)); }); }) ? 1 : 0,
            axisLabel: { color: colors.muted, formatter: function (value) { return formatNumber(value, format, true); } },
            splitLine: { lineStyle: { color: colors.line } },
        },
        series: series.map(function (s) {
            const colored = result.groups.find(function (group) { return group.seriesColor && seriesName(group) === s.name; });
            const data = s.values.map(function (value, index) {
                // Without series, each bar takes the color of its own category.
                const own = result.groups.find(function (group) { return group.groupColor && group.series == null && groupName(group) === categories[index]; });
                return own ? Object.assign({ value: value }, colorStyle(own.groupColor)) : value;
            });
            return Object.assign({ name: s.name, type: kind, data: data, tooltip: tooltipOf(s.alias) }, colorStyle(colored && colored.seriesColor), stacked ? { stack: 'total' } : {}, kind === 'line' ? { smooth: false, connectNulls: false } : {});
        }),
        legend: series.length > 1 ? base.legend : { show: false },
    });
}

let echartsPromise = null;
function loadEcharts() {
    echartsPromise = echartsPromise || import('echarts');
    return echartsPromise;
}

/** Whether a click on a group of this card goes one level down. */
function canDrill(card, result) {
    return card.dataset.drill === '1' && result.level < result.levels;
}

/** The trail «Todos › Retail › 2026» of a breakdown, each step a way back up. */
function renderCrumbs(card) {
    const old = card.querySelector('.report-drill-crumbs');
    if (old) {
        old.remove();
    }
    const path = card.drillPath || [];
    if (path.length === 0) {
        return;
    }
    const bar = element('div', 'report-drill-crumbs d-flex flex-wrap align-items-center gap-1 px-3 pt-2 small');
    const back = element('button', 'btn btn-sm btn-outline-secondary me-1', 'Volver');
    back.type = 'button';
    back.addEventListener('click', function () { drillTo(card, path.length - 1); });
    bar.append(back);
    const steps = ['Todos'].concat(card.drillLabels);
    steps.forEach(function (label, index) {
        if (index > 0) {
            bar.append(element('span', 'text-secondary', '›'));
        }
        if (index === steps.length - 1) {
            bar.append(element('strong', '', label));
            return;
        }
        const link = element('button', 'btn btn-link btn-sm p-0', label);
        link.type = 'button';
        link.addEventListener('click', function () { drillTo(card, index); });
        bar.append(link);
    });
    card.querySelector('.card-header').after(bar);
}

/** Shows the card again at `depth` steps of its trail (0 = the first level). */
function drillTo(card, depth) {
    card.drillPath = (card.drillPath || []).slice(0, depth);
    card.drillLabels = (card.drillLabels || []).slice(0, depth);
    reload(card);
}

function reload(card) {
    return load(card).then(function (json) { return render(card, json); }).catch(function (error) {
        fail(card, error instanceof Error && error.message ? error.message : 'No se pudo cargar este panel.');
    });
}

function drillInto(card, group) {
    card.drillPath = (card.drillPath || []).concat([group.group === null || group.group === undefined ? '' : String(group.group)]);
    card.drillLabels = (card.drillLabels || []).concat([groupName(group)]);
    reload(card);
}

function renderChart(body, result, card) {
    if (result.groups.length === 0) {
        body.replaceChildren(element('div', 'text-secondary', 'Sin datos.'));
        return Promise.resolve();
    }

    card.reportResult = result;

    // Going down or up a level reuses the chart already drawn, so ECharts can
    // morph the bars (or slices) of one level into the next.
    const previous = card.reportChart;
    if (previous && !previous.isDisposed() && previous.getDom().isConnected && body.contains(previous.getDom())) {
        previous.setOption(withTransition(buildOption(result, Object.assign(themeColors(), { width: previous.getWidth() })), result, card), true);
        previous.getZr().setCursorStyle(canDrill(card, result) ? 'pointer' : 'default');
        return Promise.resolve();
    }

    const holder = element('div', 'report-chart-holder');
    // Inside a dashboard cell the chart takes the height of its panel.
    holder.style.height = card.closest('.dashboard-cell') ? '100%' : '320px';
    body.textContent = 'Cargando gráfico…';

    return loadEcharts().then(function (echarts) {
        body.replaceChildren(holder);
        const chart = echarts.init(holder);
        const draw = function () { if (chart.isDisposed()) { return; } chart.setOption(withTransition(buildOption(card.reportResult, Object.assign(themeColors(), { width: chart.getWidth() })), card.reportResult, card), true); };
        draw();

        chart.getZr().setCursorStyle(canDrill(card, result) ? 'pointer' : 'default');
        chart.on('click', function (params) {
            const current = card.reportResult;
            if (!canDrill(card, current)) {
                return;
            }
            const group = current.groups.find(function (g) { return !g.isOthers && groupName(g) === params.name; });
            if (group) {
                drillInto(card, group);
            }
        });

        new ResizeObserver(function () { chart.resize(); }).observe(holder);
        new MutationObserver(draw).observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });
        card.reportChart = chart;
    });
}

/**
 * Adds the animation between levels: every point knows the group it belongs to
 * (the one chosen above) and the group it opens, which is what ECharts needs to
 * split a bar into the bars below it and to join them back.
 */
function withTransition(option, result, card) {
    const key = 'g:' + (card.drillPath || []).join('/');
    option.animationDurationUpdate = 1000;
    option.animationEasingUpdate = 'cubicInOut';
    (option.series || []).forEach(function (series) {
        if (series.type === 'radar' || !Array.isArray(series.data)) {
            return;
        }
        series.dataGroupId = key;
        series.universalTransition = { enabled: true, divideShape: 'clone' };
        series.data = series.data.map(function (item, index) {
            const point = (item !== null && typeof item === 'object' && !Array.isArray(item)) ? item : { value: item };
            const name = point.name !== undefined ? point.name : (option.xAxis && option.xAxis.data ? option.xAxis.data[index] : String(index));
            const group = result.groups.find(function (g) { return groupName(g) === name; });
            const value = group === undefined || group.group === null || group.group === undefined ? '' : String(group.group);
            return Object.assign(point, { groupId: key, childGroupId: key + '/' + value, name: name });
        });
    });

    return option;
}

function render(card, result) {
    const body = card.querySelector('.report-widget-body');
    body.classList.remove('text-secondary');
    if (result.missing) {
        body.replaceChildren(element('div', 'text-secondary', 'El informe de este panel ya no existe.'));
        return Promise.resolve();
    }
    const title = card.querySelector('.card-title');
    if (title && !title.textContent && result.name) {
        title.textContent = result.name;
    }
    const data = result.result || result;
    card.dataset.drill = result.drillDown ? '1' : '0';
    renderCrumbs(card);
    if (data.chart !== 'kpi' && data.chart !== 'list') {
        return renderChart(body, data, card);
    }
    // A counter or a list takes the place of the chart: free it, a new one is drawn when it comes back.
    if (card.reportChart && !card.reportChart.isDisposed()) {
        card.reportChart.dispose();
    }
    card.reportChart = null;
    if (data.chart === 'kpi') {
        renderKpi(body, data);
        return Promise.resolve();
    }
    renderList(body, data);
    return Promise.resolve();
}

function fail(card, message) {
    // The body may have been replaced by a chart that never drew: rebuild it.
    card.querySelector('.card-body').replaceChildren(element('div', 'report-widget-body text-danger', message));
}

function load(card) {
    const inline = card.querySelector('script.report-widget-data');
    if (inline) {
        return Promise.resolve(JSON.parse(inline.textContent));
    }
    const path = card.drillPath || [];
    const url = path.length === 0 ? card.dataset.url : card.dataset.url + (card.dataset.url.includes('?') ? '&' : '?') + path.map(function (value) { return 'path[]=' + encodeURIComponent(value); }).join('&');
    return fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(function (response) {
        return response.json().then(function (json) {
            if (!response.ok) {
                throw new Error(json.error || 'No se pudo cargar este panel.');
            }
            return json;
        });
    });
}

export function initReportWidgets(root) {
    root.querySelectorAll('[data-report-widget]').forEach(function (card) {
        if (card.dataset.reportWidgetReady) {
            return;
        }
        card.dataset.reportWidgetReady = '1';
        reload(card);
    });
}
