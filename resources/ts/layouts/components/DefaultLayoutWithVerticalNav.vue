<script lang="ts" setup>
import { onMounted } from 'vue'
import { storeToRefs } from 'pinia'
import { useWindowSize } from '@vueuse/core'

import { useNavigationStore } from '@/stores/navigation'
import { useThemeConfig } from '@core/composable/useThemeConfig'

// Components
import Footer from '@/layouts/components/Footer.vue'
import NavBarI18n from '@/layouts/components/NavBarI18n.vue'
import NavBarNotifications from '@/layouts/components/NavBarNotifications.vue'
import NavbarShortcuts from '@/layouts/components/NavbarShortcuts.vue'
import NavbarThemeSwitcher from '@/layouts/components/NavbarThemeSwitcher.vue'
import NavSearchBar from '@/layouts/components/NavSearchBar.vue'
import ImpersonationBanner from '@/layouts/components/ImpersonationBanner.vue'
import UserProfile from '@/layouts/components/UserProfile.vue'

// @layouts plugin
import { VerticalNavLayout } from '@layouts'

const navigationStore = useNavigationStore()

const {
  items: navItems,
  loaded: navigationLoaded,
} = storeToRefs(navigationStore)

const {
  appRouteTransition,
  isLessThanOverlayNavBreakpoint,
} = useThemeConfig()

const { width: windowWidth } = useWindowSize()

/*
|--------------------------------------------------------------------------
| Dahulu di sini ada navigationRenderKey, dan ia yang me-refresh halaman
|--------------------------------------------------------------------------
| Isinya JSON.stringify(navItems), dipasang sebagai :key pada
| VerticalNavLayout "untuk memaksa navigation render ulang ketika menu
| berubah".
|
| Yang dipaksa render ulang ternyata BUKAN hanya menunya. VerticalNavLayout
| membungkus sidebar, navbar, DAN <RouterView> -- seluruh isi halaman. Mengubah
| :key sebuah komponen berarti membongkar dan memasang ulang komponen itu
| beserta segala isinya, jadi setiap kali teks JSON-nya berubah, HALAMAN YANG
| SEDANG DIBUKA ikut dibongkar: onMounted berjalan lagi, saringan kembali ke
| nilai awal, daftar dimuat ulang dari halaman pertama, dan gulungan melompat
| ke atas.
|
| Angka badge ikut masuk ke dalam teks JSON itu. Jadi menyetujui satu dokumen
| -- yang menurunkan badge dari 1 ke 0 -- membongkar seluruh halaman. Itulah
| yang selama ini terbaca sebagai "halamannya ter-refresh sesudah approve",
| dan ia terjadi di SETIAP modul yang menyegarkan badge-nya, bukan hanya
| Petty Cash.
|
| Kuncinya pun tidak diperlukan: navItems adalah prop yang reaktif, dan
| VerticalNav sudah menggambar ulang daftarnya sendiri lewat computed
| safeNavItems begitu prop itu berubah. Yang dipaksakan kunci ini adalah
| pekerjaan yang memang sudah dikerjakan Vue -- dengan ongkos membongkar
| seluruh halaman.
|--------------------------------------------------------------------------
*/

onMounted(async () => {
  /*
  |--------------------------------------------------------------------------
  | Jika navigation belum pernah dimuat, ambil dari localStorage lebih dahulu
  |--------------------------------------------------------------------------
  */
  if (!navigationLoaded.value)
    navigationStore.loadFromLocal()

  /*
  |--------------------------------------------------------------------------
  | Jika localStorage kosong tetapi user sudah login, ambil dari API
  |--------------------------------------------------------------------------
  */
  if (navItems.value.length === 0 && localStorage.getItem('access_token')) {
    try {
      await navigationStore.fetchFromApi(true)
    }
    catch (error) {
      console.error(
        'Gagal memuat menu navigation:',
        error,
      )
    }
  }
})
</script>

<template>
  <VerticalNavLayout :nav-items="navItems">
    <!-- 👉 navbar -->
    <template #navbar="{ toggleVerticalOverlayNavActive }">
      <div class="d-flex h-100 align-center">
        <VBtn
          v-if="isLessThanOverlayNavBreakpoint(windowWidth)"
          icon
          variant="text"
          color="default"
          class="ms-n3"
          size="small"
          @click="toggleVerticalOverlayNavActive(true)"
        >
          <VIcon
            icon="mdi-menu"
            size="24"
          />
        </VBtn>

        <!-- <NavSearchBar class="ms-lg-n3" /> -->

        <VSpacer />

        <NavBarI18n />
        <NavbarThemeSwitcher />
        <NavbarShortcuts />
        <NavBarNotifications class="me-2" />
        <UserProfile />
      </div>
    </template>

    <!-- 👉 Banner penyamaran: harus di atas isi halaman, di semua halaman -->
    <ImpersonationBanner />

    <!-- 👉 Pages -->
    <RouterView v-slot="{ Component, route }">
      <Transition
        :name="appRouteTransition"
        mode="out-in"
      >
        <Component
          :is="Component"
          :key="route.path"
        />
      </Transition>
    </RouterView>

    <!-- 👉 Footer -->
    <template #footer>
      <Footer />
    </template>

    <!-- 👉 Customizer -->
    <TheCustomizer />
  </VerticalNavLayout>
</template>
