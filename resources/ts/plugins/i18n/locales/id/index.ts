import auth from './auth.json'
import businessTrip from './businessTrip.json'
import businessTripExpenseCategory from './businessTripExpenseCategory.json'
import journal_voucher from './journal_voucher.json'
import other_payment from './other_payment.json'
import cashAdvance from './cashAdvance.json'
import cashAdvanceRealization from './cashAdvanceRealization.json'
import claim from './claim.json'
import common from './common.json'
import dashboard from './dashboard.json'
import errorPage from './errorPage.json'
import fundRequestLimit from './fundRequestLimit.json'
import navigation from './navigation.json'
import paymentSchedule from './paymentSchedule.json'
import pettyCash from './pettyCash.json'
import purchaseRequest from './purchaseRequest.json'
import queueHealth from './queueHealth.json'
import purchaseOrder from './purchaseOrder.json'
import goodsReceive from './goodsReceive.json'
import goodsReturn from './goodsReturn.json'
import vendor from './vendor.json'

export default {
  auth,
  common,
  dashboard,
  errorPage,
  purchaseRequest,
  purchaseOrder,
  goodsReceive,
  goodsReturn,
  vendor,
  cashAdvance,
  cashAdvanceRealization,
  claim,
  queueHealth,
  paymentSchedule,
  pettyCash,
  journal_voucher,
  other_payment,
  fundRequestLimit,
  businessTrip,
  businessTripExpenseCategory,

  /*
   * navigation.json di-spread di root (bukan dinamai `navigation: {...}`)
   * karena komponen sidebar (VerticalNavLink/VerticalNavGroup) memanggil
   * t(item.title) langsung dengan judul menu mentah dari database sebagai
   * key, tanpa prefix -- ini pola bawaan template Materio yang sudah ada,
   * bukan sesuatu yang kita ubah.
   */
  ...navigation,
}
