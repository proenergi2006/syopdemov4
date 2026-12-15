import type { VerticalNavItems } from '@/@layouts/types'
import axios from '@axios'
import { defineStore } from 'pinia'

/*
|--------------------------------------------------------------------------
| Menempelkan angka badge ke menu yang SUDAH ADA
|--------------------------------------------------------------------------
| Dahulu refreshBadges() mengganti seluruh `items`. Namanya menyebut badge,
| tetapi yang terjadi adalah seluruh menu sidebar dibangun ulang: setiap kali
| sebuah dokumen disetujui, nav kiri digambar ulang dari nol. Itulah sebagian
| dari yang terbaca sebagai "halamannya ter-refresh" sesudah approve.
|
| Padahal yang berubah hanya angkanya. Menunya sendiri milik akun yang sama,
| dari permintaan yang sama, dengan susunan yang sama persis.
|
| Karena itu kedua pohon ditelusuri BERDAMPINGAN MENURUT URUTANNYA, bukan
| dicocokkan lewat kunci. Jalur tidak bisa dipakai sebagai kunci: menu induk
| tidak punya jalur, dan judul bisa kembar antar section. Urutan bisa --
| selama susunannya memang sama, dan itu diperiksa.
|
| Mengembalikan false bila susunannya BERBEDA: menu baru muncul, izin
| berubah, atau akunnya berganti. Di situ penempelan tidak sah, dan
| pemanggilnya mengganti seluruh menu seperti dahulu. Jadi yang dihemat
| adalah hal yang memang tidak perlu dikerjakan -- bukan ketepatan.
|--------------------------------------------------------------------------
*/
interface SimpulNav {
  heading?: string
  title?: string
  children?: SimpulNav[]
  badge_count?: number
  badgeContent?: string
  badgeClass?: string
  [kunci: string]: unknown
}

/*
| Dua simpul menempati tempat yang sama di pohonnya: judulnya sama, dan
| keduanya sama-sama punya anak atau sama-sama tidak. Section heading ikut
| terperiksa di sini lewat `heading`; ia memang tidak pernah berbadge, tetapi
| tetap harus sejajar supaya urutan di bawahnya bisa dipercaya.
*/
const sejajar = (sisiLama?: SimpulNav, sisiBaru?: SimpulNav): boolean => {
  if (!sisiLama || !sisiBaru)
    return false

  const judulLama = String(sisiLama.heading ?? sisiLama.title ?? '')
  const judulBaru = String(sisiBaru.heading ?? sisiBaru.title ?? '')

  if (judulLama !== judulBaru)
    return false

  return Array.isArray(sisiLama.children) === Array.isArray(sisiBaru.children)
}

/*
| Angkanya DISALIN, objeknya tidak diganti. Mengganti objeknya membuat Vue
| menggambar ulang item itu beserta seluruh anaknya -- persis yang sedang
| dihindari di sini.
*/
const salinAngka = (sisiLama: SimpulNav, sisiBaru: SimpulNav): void => {
  if (sisiBaru.badge_count) {
    sisiLama.badge_count = sisiBaru.badge_count
    sisiLama.badgeContent = sisiBaru.badgeContent
    sisiLama.badgeClass = sisiBaru.badgeClass

    return
  }

  delete sisiLama.badge_count
  delete sisiLama.badgeContent
  delete sisiLama.badgeClass
}

const tempelkanBadge = (lama: SimpulNav[], baru: SimpulNav[]): boolean => {
  if (!Array.isArray(lama) || !Array.isArray(baru) || lama.length !== baru.length)
    return false

  for (let i = 0; i < lama.length; i++) {
    if (!sejajar(lama[i], baru[i]))
      return false

    const anak = lama[i].children

    if (Array.isArray(anak) && !tempelkanBadge(anak, baru[i].children ?? []))
      return false

    salinAngka(lama[i], baru[i])
  }

  return true
}

export const useNavigationStore = defineStore('navigation', {
  state: () => ({
    items: [] as VerticalNavItems,
    loaded: false,
    loading: false,
    loadedUserId: null as number | null,
  }),

  actions: {
    getCurrentUserId(): number | null {
      try {
        const rawUser = localStorage.getItem('userData')

        if (!rawUser)
          return null

        const userData = JSON.parse(rawUser)

        return userData?.id
          ? Number(userData.id)
          : null
      }
      catch {
        return null
      }
    },

    normalizeNavigationItems(items: any[]): any[] {
      return items.map(item => {
        const badgeCount = Number(
          item.badge_count
          ?? item.badgeCount
          ?? item.badgeContent
          ?? 0,
        )

        const normalizedItem = {
          ...item,
        }

        if (badgeCount > 0) {
          normalizedItem.badge_count = badgeCount
          normalizedItem.badgeContent = badgeCount > 99
            ? '99+'
            : String(badgeCount)

          normalizedItem.badgeClass = item.badgeClass || 'bg-error'
        }
        else {
          delete normalizedItem.badge_count
          delete normalizedItem.badgeContent
          delete normalizedItem.badgeClass
        }

        if (Array.isArray(item.children)) {
          normalizedItem.children = this.normalizeNavigationItems(item.children)
        }

        return normalizedItem
      })
    },

    loadFromLocal(): void {
      try {
        const raw = localStorage.getItem('navItems')

        const parsedItems = raw
          ? JSON.parse(raw)
          : []

        this.items = Array.isArray(parsedItems)
          ? this.normalizeNavigationItems(parsedItems) as VerticalNavItems
          : []

        this.loadedUserId = this.getCurrentUserId()
        this.loaded = false
      }
      catch {
        this.items = []
        this.loadedUserId = null
        this.loaded = true
      }
    },

    async fetchFromApi(force = false): Promise<void> {
      if (this.loading)
        return

      const currentUserId = this.getCurrentUserId()

      const sameUser = (
        currentUserId !== null
        && this.loadedUserId !== null
        && currentUserId === this.loadedUserId
      )

      /*
      |--------------------------------------------------------------------------
      | Gunakan cache hanya jika:
      | - bukan force refresh
      | - menu sudah loaded
      | - user masih sama
      | - items sudah ada
      |--------------------------------------------------------------------------
      |
      | Untuk update badge approval PR/PO, panggil:
      | fetchFromApi(true)
      |--------------------------------------------------------------------------
      */
      // if (
      //   !force
      //   && this.loaded
      //   && sameUser
      //   && this.items.length > 0
      // ) {
      //   return
      // }

      this.loading = true

      try {
        const response = await axios.get('/master/menus/navigation', {
          headers: {
            Accept: 'application/json',
          },
          params: {
            _t: Date.now(),
          },
        })

        /*
        |--------------------------------------------------------------------------
        | Sesuaikan dengan bentuk response API
        |--------------------------------------------------------------------------
        |
        | Mendukung:
        | - response langsung array;
        | - response { data: [...] }.
        |--------------------------------------------------------------------------
        */
        const responseItems = Array.isArray(response.data)
          ? response.data
          : Array.isArray(response.data?.data)
            ? response.data.data
            : []

        const normalizedItems = this.normalizeNavigationItems(responseItems)

        this.items = normalizedItems as VerticalNavItems
        this.loadedUserId = currentUserId
        this.loaded = true

        localStorage.setItem(
          'navItems',
          JSON.stringify(normalizedItems),
        )
      }
      catch (error) {
        /*
        |--------------------------------------------------------------------------
        | Jangan biarkan menu akun lama tetap tampil jika fetch gagal
        |--------------------------------------------------------------------------
        */
        this.clearNavigation()

        throw error
      }
      finally {
        this.loading = false
      }
    },

    /*
    |--------------------------------------------------------------------------
    | Menyegarkan ANGKA badge, bukan menunya
    |--------------------------------------------------------------------------
    | Tiga hal yang sengaja berbeda dari fetchFromApi():
    |
    | 1. `loading` TIDAK dinyalakan. Ia milik pemuatan menu yang sesungguhnya;
    |    menyalakannya di sini membuat sidebar memperlihatkan keadaan "sedang
    |    dimuat" setiap kali sebuah dokumen disetujui.
    |
    | 2. navItems TIDAK dihapus lebih dulu. Dahulu ia dihapus SEBELUM
    |    permintaannya berangkat, dan fetchFromApi memanggil clearNavigation()
    |    bila gagal -- jadi satu penyegaran badge yang gagal MENGOSONGKAN
    |    seluruh menu sidebar. Sekarang kegagalan tidak mengubah apa pun:
    |    angkanya tertinggal basi, dan itu jauh lebih baik daripada menu yang
    |    lenyap.
    |
    | 3. Hasilnya ditempelkan ke menu yang sudah ada. Lihat tempelkanBadge().
    |--------------------------------------------------------------------------
    */
    async refreshBadges(): Promise<void> {
      /*
      | Belum ada menu untuk ditempeli -- halaman baru dibuka dan pemuatan
      | pertamanya belum selesai. Di sini pemuatan penuh memang yang benar.
      */
      if (!this.items.length) {
        await this.fetchFromApi(true)

        return
      }

      try {
        const response = await axios.get('/master/menus/navigation', {
          headers: {
            Accept: 'application/json',
          },
          params: {
            _t: Date.now(),
          },
        })

        const responseItems = Array.isArray(response.data)
          ? response.data
          : Array.isArray(response.data?.data)
            ? response.data.data
            : []

        if (!responseItems.length)
          return

        const normalizedItems = this.normalizeNavigationItems(responseItems)

        /* Susunannya berbeda: menunya sendiri berubah, bukan cuma angkanya. */
        if (!tempelkanBadge(
          this.items as unknown as SimpulNav[],
          normalizedItems as SimpulNav[],
        )) {
          this.items = normalizedItems as VerticalNavItems
          this.loadedUserId = this.getCurrentUserId()
          this.loaded = true
        }

        localStorage.setItem('navItems', JSON.stringify(this.items))
      }
      catch {
        /*
        | Menunya DIBIARKAN APA ADANYA. Lihat alasan nomor 2 di atas: badge
        | yang basi bisa dikenali dari angkanya yang tidak turun; menu yang
        | kosong tidak bisa dikenali sebagai apa pun.
        */
      }
    },

    setItems(items: VerticalNavItems): void {
      const normalizedItems = this.normalizeNavigationItems(
        Array.isArray(items)
          ? items
          : [],
      )

      this.items = normalizedItems as VerticalNavItems
      this.loadedUserId = this.getCurrentUserId()
      this.loaded = false

      localStorage.setItem(
        'navItems',
        JSON.stringify(this.items),
      )
    },

    clearNavigation(): void {
      /*
      |--------------------------------------------------------------------------
      | Kosongkan reactive state Pinia
      |--------------------------------------------------------------------------
      */
      this.items = []
      this.loaded = false
      this.loading = false
      this.loadedUserId = null

      /*
      |--------------------------------------------------------------------------
      | Hapus cache menu browser
      |--------------------------------------------------------------------------
      */
      localStorage.removeItem('navItems')
      sessionStorage.removeItem('navItems')
    },
  },
})