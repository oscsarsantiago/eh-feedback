// For e2e/board.e2e.mjs: React 19 (this project's own copy) as the browser globals React / ReactDOM,
// the way newer WordPress versions provide it to plugins (script handles 'react' and 'react-dom').
import * as React from 'react';
import * as ReactDOM from 'react-dom';
import * as ReactDOMClient from 'react-dom/client';

window.React = React;
window.ReactDOM = { ...ReactDOM, ...ReactDOMClient };
