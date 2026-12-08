import { createInertiaApp } from '@inertiajs/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { createRoot } from 'react-dom/client'
import type { ComponentType } from 'react'
import '../css/app.css'
import { ErrorBoundary } from './components/error-boundary'
import { installGlobalErrorHandlers } from './lib/error-reporter'

installGlobalErrorHandlers()

const pages = import.meta.glob<{ default: ComponentType }>('./pages/**/*.tsx')

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      refetchOnWindowFocus: false,
      retry: 1,
      // In-memory only (never persisted to disk): repeat visits to a page within a minute reuse the data instead of
      // hitting the server. Cleared on logout and on idle sign-out. Reference data sets a longer staleTime itself.
      staleTime: 60_000,
      gcTime: 10 * 60_000,
    },
  },
})

createInertiaApp({
  title: (title) => title ? `${title} — MyIPStrategy` : 'MyIPStrategy — Enterprise IP Management',
  resolve: (name) => pages[`./pages/${name}.tsx`]?.(),
  setup({ el, App, props }) {
    createRoot(el).render(
      <QueryClientProvider client={queryClient}>
        <ErrorBoundary>
          <App {...props} />
        </ErrorBoundary>
      </QueryClientProvider>,
    )
  },
})
