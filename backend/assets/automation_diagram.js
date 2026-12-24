// Draws the BPMN process of an automation rule. The server sends the process
// without positions; bpmn-auto-layout places it and bpmn-js shows it, read only.
import NavigatedViewer from 'bpmn-js/lib/NavigatedViewer';
import { layoutProcess } from 'bpmn-auto-layout';
import 'bpmn-js/dist/assets/diagram-js.css';
import 'bpmn-js/dist/assets/bpmn-js.css';
import 'bpmn-js/dist/assets/bpmn-font/css/bpmn-embedded.css';

export function initAutomationDiagram(document) {
    const card = document.querySelector('[data-automation-diagram]');
    const data = document.getElementById('automation-diagram-data');
    if (!card || !data) {
        return;
    }

    const diagrams = JSON.parse(data.textContent);
    const canvasElement = card.querySelector('[data-diagram-canvas]');
    const error = card.querySelector('[data-diagram-error]');
    const loading = card.querySelector('[data-diagram-loading]');
    let requested = 0;
    const viewer = new NavigatedViewer({ container: canvasElement });
    let shown = null;

    const fit = () => viewer.get('canvas').zoom('fit-viewport', 'auto');

    // A long process fitted whole is unreadable: start at a readable size on
    // the rule being edited; the fit button shows the whole of it.
    const focus = () => {
        const canvas = viewer.get('canvas');
        fit();
        // The rule may also appear inside a collapsed chain: take the box that
        // is on the level being shown.
        const onThisLevel = (element) => {
            let parent = element.parent;
            while (parent && parent !== canvas.getRootElement()) {
                parent = parent.parent;
            }
            return parent !== null && parent !== undefined;
        };
        const current = shown && shown.highlight.map((id) => viewer.get('elementRegistry').get(id)).find((element) => element && onThisLevel(element));
        if (!current || canvas.zoom() >= 0.8) {
            return;
        }
        const size = canvas.getSize();
        const width = size.width / 0.8;
        const height = size.height / 0.8;
        canvas.viewbox({ x: current.x + current.width / 2 - width / 2, y: current.y + current.height / 2 - height / 2, width, height });
    };

    viewer.on('element.click', (event) => {
        // Anything inside a rule's box leads to that rule.
        let element = event.element;
        while (element && !(shown && shown.links[element.id])) {
            element = element.parent;
        }
        if (element && !shown.highlight.includes(element.id)) {
            window.location.href = shown.links[element.id];
        }
    });

    // Opening a collapsed group of rules changes the root: fit it too.
    viewer.on('root.set', () => { if (shown) { window.requestAnimationFrame(fit); } });

    async function show(key) {
        const diagram = diagrams.find((item) => item.key === key) || diagrams[0];
        const request = ++requested;
        loading.hidden = false;
        // Placing a large process blocks the page: let the spinner be painted first.
        await new Promise((resolve) => setTimeout(resolve, 50));
        try {
            const result = await layoutProcess(diagram.xml);
            await viewer.importXML(typeof result === 'string' ? result : result.xml);
        } catch (failure) {
            console.error(failure);
            error.hidden = false;
            canvasElement.hidden = true;
            loading.hidden = true;
            return;
        }
        shown = diagram;
        const canvas = viewer.get('canvas');
        const registry = viewer.get('elementRegistry');
        Object.keys(diagram.links).forEach((id) => {
            if (registry.get(id)) {
                canvas.addMarker(id, diagram.highlight.includes(id) ? 'xp-current' : 'xp-link');
            }
        });
        focus();
        if (request === requested) {
            loading.hidden = true;
        }
    }

    card.addEventListener('click', (event) => {
        const tab = event.target.closest('[data-diagram-tab]');
        if (tab) {
            card.querySelectorAll('[data-diagram-tab]').forEach((button) => button.classList.toggle('active', button === tab));
            card.querySelectorAll('[data-diagram-order]').forEach((list) => { list.hidden = list.dataset.diagramOrder !== tab.dataset.diagramTab; });
            show(tab.dataset.diagramTab);
            return;
        }
        const zoom = event.target.closest('[data-diagram-zoom]');
        if (zoom) {
            if (zoom.dataset.diagramZoom === 'fit') {
                fit();
            } else {
                viewer.get('zoomScroll').stepZoom(zoom.dataset.diagramZoom === 'in' ? 1 : -1);
            }
        }
    });

    const active = card.querySelector('[data-diagram-tab].active');
    show(active ? active.dataset.diagramTab : new URLSearchParams(window.location.search).get('momento'));
}
