import { Component, type ErrorInfo, type ReactNode } from 'react'
import { reportClientError } from '../lib/error-reporter'

interface Props { children: ReactNode }
interface State { failed: boolean }

/** Catches render errors anywhere below it, reports them, and shows a recoverable message instead of a blank page. */
export class ErrorBoundary extends Component<Props, State> {
  state: State = { failed: false }

  static getDerivedStateFromError(): State {
    return { failed: true }
  }

  componentDidCatch(error: Error, info: ErrorInfo): void {
    reportClientError('render', error, info.componentStack ?? undefined)
  }

  render(): ReactNode {
    if (!this.state.failed) return this.props.children
    return (
      <div role="alert" style={{ padding: '3rem', textAlign: 'center', fontFamily: 'sans-serif' }}>
        <h1 style={{ fontSize: '1.25rem', marginBottom: '0.5rem' }}>Something went wrong on this page</h1>
        <p style={{ marginBottom: '1rem' }}>The problem has been reported. Reloading usually fixes it.</p>
        <button type="button" onClick={() => window.location.reload()} style={{ padding: '0.5rem 1rem' }}>Reload page</button>
      </div>
    )
  }
}
