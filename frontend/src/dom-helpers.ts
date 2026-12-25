export function requireElements(root: ParentNode, scope: string) {
  return <T extends Element>(selector: string): T => {
    const element = root.querySelector<T>(selector);
    if (element === null) throw new Error(`Missing ${scope} element: ${selector}`);
    return element;
  };
}

export function placeNodeAtPosition(parent: Element, node: Element, index: number): void {
  if (parent.children.item(index) === node) return;
  parent.insertBefore(node, parent.children.item(index));
}
