import AuthController from './AuthController'
import ProfileController from './ProfileController'
import CatalogController from './CatalogController'
import CartController from './CartController'
import TwoFactorController from './TwoFactorController'
import CheckoutController from './CheckoutController'
import DestinationController from './DestinationController'
import OrderController from './OrderController'
import ReviewReportController from './ReviewReportController'
import AddressController from './AddressController'
import NotificationController from './NotificationController'

const V1 = {
    AuthController: Object.assign(AuthController, AuthController),
    ProfileController: Object.assign(ProfileController, ProfileController),
    CatalogController: Object.assign(CatalogController, CatalogController),
    CartController: Object.assign(CartController, CartController),
    TwoFactorController: Object.assign(TwoFactorController, TwoFactorController),
    CheckoutController: Object.assign(CheckoutController, CheckoutController),
    DestinationController: Object.assign(DestinationController, DestinationController),
    OrderController: Object.assign(OrderController, OrderController),
    ReviewReportController: Object.assign(ReviewReportController, ReviewReportController),
    AddressController: Object.assign(AddressController, AddressController),
    NotificationController: Object.assign(NotificationController, NotificationController),
}

export default V1