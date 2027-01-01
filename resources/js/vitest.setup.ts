/**
 * happy-dom gives `FormData` no `Symbol.toStringTag`. Vue then wraps a
 * `FormData` that sits in a `ref` in a reactive proxy, and the proxy cannot
 * read the private fields of happy-dom's `FormData`. Browsers set the tag to
 * "FormData", so Vue does not wrap it there. The `<Form>` component of
 * Inertia 3.12 keeps its default data in such a `ref`.
 */
if (
    !Object.prototype.hasOwnProperty.call(
        FormData.prototype,
        Symbol.toStringTag,
    )
) {
    Object.defineProperty(FormData.prototype, Symbol.toStringTag, {
        value: 'FormData',
        configurable: true,
    });
}
