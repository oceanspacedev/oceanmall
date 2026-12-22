import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../../wayfinder'
import shipments from './shipments'
import returns from './returns'
import paymentProof from './payment-proof'
import paymentProofs from './payment-proofs'
/**
* @see \App\Http\Controllers\Account\OrderController::show
* @see app/Http/Controllers/Account/OrderController.php:119
* @route '/account/orders/{order}'
*/
export const show = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/account/orders/{order}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Account\OrderController::show
* @see app/Http/Controllers/Account/OrderController.php:119
* @route '/account/orders/{order}'
*/
show.url = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { order: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { order: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            order: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        order: typeof args.order === 'object'
        ? args.order.public_id
        : args.order,
    }

    return show.definition.url
            .replace('{order}', parsedArgs.order.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Account\OrderController::show
* @see app/Http/Controllers/Account/OrderController.php:119
* @route '/account/orders/{order}'
*/
show.get = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Account\OrderController::show
* @see app/Http/Controllers/Account/OrderController.php:119
* @route '/account/orders/{order}'
*/
show.head = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Account\OrderController::show
* @see app/Http/Controllers/Account/OrderController.php:119
* @route '/account/orders/{order}'
*/
const showForm = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Account\OrderController::show
* @see app/Http/Controllers/Account/OrderController.php:119
* @route '/account/orders/{order}'
*/
showForm.get = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Account\OrderController::show
* @see app/Http/Controllers/Account/OrderController.php:119
* @route '/account/orders/{order}'
*/
showForm.head = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

show.form = showForm

/**
* @see \App\Http\Controllers\OrderInvoiceController::invoice
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
export const invoice = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: invoice.url(args, options),
    method: 'get',
})

invoice.definition = {
    methods: ["get","head"],
    url: '/account/orders/{order}/invoice',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\OrderInvoiceController::invoice
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
invoice.url = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { order: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { order: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            order: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        order: typeof args.order === 'object'
        ? args.order.public_id
        : args.order,
    }

    return invoice.definition.url
            .replace('{order}', parsedArgs.order.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\OrderInvoiceController::invoice
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
invoice.get = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: invoice.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::invoice
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
invoice.head = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: invoice.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::invoice
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
const invoiceForm = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: invoice.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::invoice
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
invoiceForm.get = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: invoice.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::invoice
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
invoiceForm.head = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: invoice.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

invoice.form = invoiceForm

/**
* @see \App\Http\Controllers\Account\RetryOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/RetryOrderPaymentController.php:16
* @route '/account/orders/{order}/retry-payment'
*/
export const retryPayment = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retryPayment.url(args, options),
    method: 'post',
})

retryPayment.definition = {
    methods: ["post"],
    url: '/account/orders/{order}/retry-payment',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Account\RetryOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/RetryOrderPaymentController.php:16
* @route '/account/orders/{order}/retry-payment'
*/
retryPayment.url = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { order: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { order: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            order: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        order: typeof args.order === 'object'
        ? args.order.public_id
        : args.order,
    }

    return retryPayment.definition.url
            .replace('{order}', parsedArgs.order.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Account\RetryOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/RetryOrderPaymentController.php:16
* @route '/account/orders/{order}/retry-payment'
*/
retryPayment.post = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retryPayment.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Account\RetryOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/RetryOrderPaymentController.php:16
* @route '/account/orders/{order}/retry-payment'
*/
const retryPaymentForm = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: retryPayment.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Account\RetryOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/RetryOrderPaymentController.php:16
* @route '/account/orders/{order}/retry-payment'
*/
retryPaymentForm.post = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: retryPayment.url(args, options),
    method: 'post',
})

retryPayment.form = retryPaymentForm

/**
* @see \App\Http\Controllers\Account\SyncOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/SyncOrderPaymentController.php:16
* @route '/account/orders/{order}/sync-payment'
*/
export const syncPayment = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: syncPayment.url(args, options),
    method: 'post',
})

syncPayment.definition = {
    methods: ["post"],
    url: '/account/orders/{order}/sync-payment',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Account\SyncOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/SyncOrderPaymentController.php:16
* @route '/account/orders/{order}/sync-payment'
*/
syncPayment.url = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { order: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { order: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            order: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        order: typeof args.order === 'object'
        ? args.order.public_id
        : args.order,
    }

    return syncPayment.definition.url
            .replace('{order}', parsedArgs.order.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Account\SyncOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/SyncOrderPaymentController.php:16
* @route '/account/orders/{order}/sync-payment'
*/
syncPayment.post = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: syncPayment.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Account\SyncOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/SyncOrderPaymentController.php:16
* @route '/account/orders/{order}/sync-payment'
*/
const syncPaymentForm = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: syncPayment.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Account\SyncOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/SyncOrderPaymentController.php:16
* @route '/account/orders/{order}/sync-payment'
*/
syncPaymentForm.post = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: syncPayment.url(args, options),
    method: 'post',
})

syncPayment.form = syncPaymentForm

/**
* @see \App\Http\Controllers\Account\ConfirmOrderReceivedController::__invoke
* @see app/Http/Controllers/Account/ConfirmOrderReceivedController.php:16
* @route '/account/orders/{order}/confirm-received'
*/
export const confirmReceived = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: confirmReceived.url(args, options),
    method: 'post',
})

confirmReceived.definition = {
    methods: ["post"],
    url: '/account/orders/{order}/confirm-received',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Account\ConfirmOrderReceivedController::__invoke
* @see app/Http/Controllers/Account/ConfirmOrderReceivedController.php:16
* @route '/account/orders/{order}/confirm-received'
*/
confirmReceived.url = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { order: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { order: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            order: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        order: typeof args.order === 'object'
        ? args.order.public_id
        : args.order,
    }

    return confirmReceived.definition.url
            .replace('{order}', parsedArgs.order.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Account\ConfirmOrderReceivedController::__invoke
* @see app/Http/Controllers/Account/ConfirmOrderReceivedController.php:16
* @route '/account/orders/{order}/confirm-received'
*/
confirmReceived.post = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: confirmReceived.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Account\ConfirmOrderReceivedController::__invoke
* @see app/Http/Controllers/Account/ConfirmOrderReceivedController.php:16
* @route '/account/orders/{order}/confirm-received'
*/
const confirmReceivedForm = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: confirmReceived.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Account\ConfirmOrderReceivedController::__invoke
* @see app/Http/Controllers/Account/ConfirmOrderReceivedController.php:16
* @route '/account/orders/{order}/confirm-received'
*/
confirmReceivedForm.post = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: confirmReceived.url(args, options),
    method: 'post',
})

confirmReceived.form = confirmReceivedForm

/**
* @see \App\Http\Controllers\Account\OrderActionController::cancel
* @see app/Http/Controllers/Account/OrderActionController.php:22
* @route '/account/orders/{order}/cancel'
*/
export const cancel = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: cancel.url(args, options),
    method: 'post',
})

cancel.definition = {
    methods: ["post"],
    url: '/account/orders/{order}/cancel',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Account\OrderActionController::cancel
* @see app/Http/Controllers/Account/OrderActionController.php:22
* @route '/account/orders/{order}/cancel'
*/
cancel.url = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { order: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { order: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            order: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        order: typeof args.order === 'object'
        ? args.order.public_id
        : args.order,
    }

    return cancel.definition.url
            .replace('{order}', parsedArgs.order.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Account\OrderActionController::cancel
* @see app/Http/Controllers/Account/OrderActionController.php:22
* @route '/account/orders/{order}/cancel'
*/
cancel.post = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: cancel.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Account\OrderActionController::cancel
* @see app/Http/Controllers/Account/OrderActionController.php:22
* @route '/account/orders/{order}/cancel'
*/
const cancelForm = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: cancel.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Account\OrderActionController::cancel
* @see app/Http/Controllers/Account/OrderActionController.php:22
* @route '/account/orders/{order}/cancel'
*/
cancelForm.post = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: cancel.url(args, options),
    method: 'post',
})

cancel.form = cancelForm

const orders = {
    show: Object.assign(show, show),
    invoice: Object.assign(invoice, invoice),
    retryPayment: Object.assign(retryPayment, retryPayment),
    syncPayment: Object.assign(syncPayment, syncPayment),
    shipments: Object.assign(shipments, shipments),
    confirmReceived: Object.assign(confirmReceived, confirmReceived),
    cancel: Object.assign(cancel, cancel),
    returns: Object.assign(returns, returns),
    paymentProof: Object.assign(paymentProof, paymentProof),
    paymentProofs: Object.assign(paymentProofs, paymentProofs),
}

export default orders