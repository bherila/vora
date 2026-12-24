// Text a reader sees goes through t() (docs/localization.md). This rule finds
// the words written straight into JSX: as text, or in an attribute that is
// shown or read aloud. Symbols and units such as "·" and "×" are not words.
const WORD = /\p{L}{2,}/u
const SPOKEN = new Set(['alt', 'aria-description', 'aria-label', 'aria-placeholder', 'aria-roledescription', 'aria-valuetext', 'description', 'label', 'placeholder', 'title'])
const message = 'Text for readers goes through t() from "@/lib/i18n", so it can be translated.'

const rule = {
  meta: { type: 'problem', docs: { description: 'Require translated text in JSX' }, schema: [] },
  create(context) {
    const literal = (node) => {
      if (!node) return null
      if (node.type === 'JSXExpressionContainer') return literal(node.expression)
      if (node.type === 'Literal' && typeof node.value === 'string') return node.value
      if (node.type === 'TemplateLiteral') return node.quasis.map((part) => part.value.raw).join(' ')
      return null
    }
    // <code> and <kbd> hold names of settings, commands and keys.
    const verbatim = (node) => node.parent?.type === 'JSXElement' && ['code', 'kbd', 'pre'].includes(node.parent.openingElement.name.name)

    return {
      JSXText(node) {
        if (WORD.test(node.value) && !verbatim(node)) context.report({ node, message })
      },
      JSXAttribute(node) {
        if (SPOKEN.has(node.name.name) && WORD.test(literal(node.value) ?? '')) context.report({ node, message })
      },
    }
  },
}

export default { meta: { name: 'vora' }, rules: { 'translated-text': rule } }
