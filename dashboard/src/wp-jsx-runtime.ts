// The JSX helpers (`jsx`, `jsxs`, `Fragment`) for the WordPress build only (W6).
//
// The WordPress build does not bundle React: it uses the React that WordPress itself ships
// (window.React / window.ReactDOM, script handles 'react' and 'react-dom'), as wordpress.org's
// Plugin Check asks. WordPress 6.3-6.5 have no 'react-jsx-runtime' script, so the compiled JSX
// calls these small helpers instead, which only need React.createElement (React 16.14+, so every
// React that WordPress 6.3 and later ship: 18.x, and 19 on newer WordPress).
// Same meaning as React's own runtime: `jsx` gets one child (or a dynamic list, which needs keys),
// `jsxs` gets a fixed list of children (spread, so React does not ask for keys).
import { Fragment, createElement, type ElementType, type ReactElement, type ReactNode } from 'react';

type Props = Record<string, unknown> & { children?: unknown };

function build(type: ElementType, props: Props, key: unknown, spread: boolean): ReactElement {
  const { children, ...rest } = props;
  const config: Record<string, unknown> = key === undefined ? rest : { ...rest, key };
  if (children === undefined) return createElement(type, config);
  if (spread && Array.isArray(children)) return createElement(type, config, ...(children as ReactNode[]));
  return createElement(type, config, children as ReactNode);
}

export function jsx(type: ElementType, props: Props, key?: unknown): ReactElement {
  return build(type, props, key, false);
}

export function jsxs(type: ElementType, props: Props, key?: unknown): ReactElement {
  return build(type, props, key, true);
}

export { Fragment };
