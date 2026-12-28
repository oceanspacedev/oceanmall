import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Account\SyncOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/SyncOrderPaymentController.php:16
* @route '/account/orders/{order}/sync-payment'
*/
const SyncOrderPaymentController = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: SyncOrderPaymentController.url(args, options),
    method: 'post',
})

SyncOrderPaymentController.definition = {
    methods: ["post"],
    url: '/account/orders/{order}/sync-payment',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Account\SyncOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/SyncOrderPaymentController.php:16
* @route '/account/orders/{order}/sync-payment'
*/
SyncOrderPaymentController.url = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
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

    return SyncOrderPaymentController.definition.url
            .replace('{order}', parsedArgs.order.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Account\SyncOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/SyncOrderPaymentController.php:16
* @route '/account/orders/{order}/sync-payment'
*/
SyncOrderPaymentController.post = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: SyncOrderPaymentController.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Account\SyncOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/SyncOrderPaymentController.php:16
* @route '/account/orders/{order}/sync-payment'
*/
const SyncOrderPaymentControllerForm = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: SyncOrderPaymentController.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Account\SyncOrderPaymentController::__invoke
* @see app/Http/Controllers/Account/SyncOrderPaymentController.php:16
* @route '/account/orders/{order}/sync-payment'
*/
SyncOrderPaymentControllerForm.post = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: SyncOrderPaymentController.url(args, options),
    method: 'post',
})

SyncOrderPaymentController.form = SyncOrderPaymentControllerForm

export default SyncOrderPaymentController