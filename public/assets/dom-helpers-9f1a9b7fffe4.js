export function requireElements(root, scope) {
    return (selector) => {
        const element = root.querySelector(selector);
        if (element === null)
            throw new Error(`Missing ${scope} element: ${selector}`);
        return element;
    };
}
export function placeNodeAtPosition(parent, node, index) {
    if (parent.children.item(index) === node)
        return;
    parent.insertBefore(node, parent.children.item(index));
}
