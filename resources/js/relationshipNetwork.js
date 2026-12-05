const KEYBOARD_MOVES = {
    ArrowLeft: [-16, 0],
    ArrowRight: [16, 0],
    ArrowUp: [0, -16],
    ArrowDown: [0, 16],
};

export default (initial) => ({
    positions: { ...initial },
    drag: null,
    draggedKey: null,

    get layoutChanged() {
        return Object.entries(this.positions).some(([key, { x, y }]) =>
            x !== initial[key].x || y !== initial[key].y
        );
    },

    moveNode(key, x, y) {
        // Leave room for each node's marker and its two lines of text.
        this.positions[key] = {
            x: Math.max(108, Math.min(792, x)),
            y: Math.max(34, Math.min(426, y)),
        };
    },

    nodeOffset(key) {
        const { x, y } = this.positions[key];
        return `translate(${x - initial[key].x} ${y - initial[key].y})`;
    },

    graphPoint(event) {
        const screen = this.$refs.network.getScreenCTM();
        return screen && new DOMPoint(event.clientX, event.clientY).matrixTransform(screen.inverse());
    },

    beginDrag(key, event) {
        if (this.drag || event.button !== 0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;

        const point = this.graphPoint(event);
        if (!point) return;

        this.draggedKey = null;
        this.drag = {
            key,
            pointerId: event.pointerId,
            clientX: event.clientX,
            clientY: event.clientY,
            offsetX: point.x - this.positions[key].x,
            offsetY: point.y - this.positions[key].y,
            moving: false,
        };
        event.currentTarget.setPointerCapture(event.pointerId);
    },

    dragNode(event) {
        const drag = this.drag;
        if (!drag || drag.pointerId !== event.pointerId) return;
        if (!drag.moving && Math.hypot(event.clientX - drag.clientX, event.clientY - drag.clientY) < 5) return;

        const point = this.graphPoint(event);
        if (!point) return;

        drag.moving = true;
        this.moveNode(drag.key, point.x - drag.offsetX, point.y - drag.offsetY);
    },

    endDrag(event) {
        if (this.drag?.pointerId !== event.pointerId) return;
        if (this.drag.moving) this.draggedKey = this.drag.key;
        this.drag = null;
    },

    guardClick(key, event) {
        if (event.detail === 0 || this.draggedKey !== key) return;

        this.draggedKey = null;
        event.preventDefault();
        event.stopImmediatePropagation();
    },

    nudgeNode(key, event) {
        const move = KEYBOARD_MOVES[event.key];
        if (!move || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;

        event.preventDefault();
        const { x, y } = this.positions[key];
        this.moveNode(key, x + move[0], y + move[1]);
    },

    resetLayout() {
        this.positions = { ...initial };
        this.draggedKey = null;
    },

    updateEdge(element, sourceKey, targetKey, bend) {
        const source = this.positions[sourceKey];
        const target = this.positions[targetKey];
        const length = Math.max(1, Math.hypot(target.x - source.x, target.y - source.y));
        const dx = (target.x - source.x) / length;
        const dy = (target.y - source.y) / length;
        const startX = source.x + dx * 38;
        const startY = source.y + dy * 38;
        const endX = target.x - dx * 38;
        const endY = target.y - dy * 38;
        const controlX = (startX + endX) / 2 - dy * bend;
        const controlY = (startY + endY) / 2 + dx * bend;
        const labelX = (startX + 2 * controlX + endX) / 4;
        const labelY = (startY + 2 * controlY + endY) / 4;

        const path = `M ${startX} ${startY} Q ${controlX} ${controlY} ${endX} ${endY}`;
        element.querySelectorAll('path').forEach((line) => line.setAttribute('d', path));
        const badge = element.querySelector('circle');
        badge.setAttribute('cx', labelX);
        badge.setAttribute('cy', labelY);
        const label = element.querySelector('text');
        label.setAttribute('x', labelX);
        label.setAttribute('y', labelY + 5);
    },
});
