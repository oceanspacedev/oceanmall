import twoFactor from './two-factor'
import orders from './orders'
import reports from './reports'

const cpanel = {
    twoFactor: Object.assign(twoFactor, twoFactor),
    orders: Object.assign(orders, orders),
    reports: Object.assign(reports, reports),
}

export default cpanel