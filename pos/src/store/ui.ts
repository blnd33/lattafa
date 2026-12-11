import { create } from 'zustand'
import { persist } from 'zustand/middleware'
import type { Lang } from '@/data/types'

export type ThemeChoice = 'light' | 'dark' | 'system'

interface UIState {
  lang: Lang
  theme: ThemeChoice
  sidebarOpen: boolean
  setLang: (l: Lang) => void
  setTheme: (t: ThemeChoice) => void
  toggleSidebar: () => void
}

export const useUI = create<UIState>()(
  persist(
    (set) => ({
      lang: 'en',
      theme: 'system',
      sidebarOpen: true,
      setLang: (lang) => set({ lang }),
      setTheme: (theme) => set({ theme }),
      toggleSidebar: () => set((s) => ({ sidebarOpen: !s.sidebarOpen })),
    }),
    {
      name: 'lattafa-ui',
      /**
       * Whoever chose Kurdish before it was set aside is carried to English.
       *
       * The choice outlives the picker — it is kept in the browser — so without this a guest or a till that had
       * picked Kurdish would go on reading Kurdish with no way back to it shown.
       *
       * This is done on the way in rather than through persist's `migrate`, which is only consulted when the
       * saved settings carry a version number. These never have: the store had no `version` of its own, so
       * every settings already in a browser was written without one and a migration would never be reached.
       */
      merge: (saved, current) => {
        const s = { ...current, ...(saved as Partial<UIState> | undefined) }
        return (s.lang as string) === 'ku' ? { ...s, lang: 'en' as Lang } : s
      },
    },
  ),
)
