import { createInertiaApp } from '@inertiajs/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { createRoot } from 'react-dom/client'
import type { ComponentType } from 'react'
import '../css/app.css'

const pages = import.meta.glob<{ default: ComponentType }>('./pages/**/*.tsx')

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      refetchOnWindowFocus: false,
      retry: 1,
      staleTime: 30_000,
    },
  },
})

createInertiaApp({
  title: (title) => title ? `${title} — MyIPStrategy` : 'MyIPStrategy — Enterprise IP Management',
  resolve: (name) => pages[`./pages/${name}.tsx`]?.(),
  setup({ el, App, props }) {
    createRoot(el).render(
      <QueryClientProvider client={queryClient}>
        <App {...props} />
      </QueryClientProvider>,
    )
  },
})
