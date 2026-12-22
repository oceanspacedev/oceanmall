import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomerById
* @see app/Http/Controllers/OrderInvoiceController.php:43
* @route '/orders/id/{order}/invoice/signed'
*/
export const signedCustomerById = (args: { order: string | number } | [order: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: signedCustomerById.url(args, options),
    method: 'get',
})

signedCustomerById.definition = {
    methods: ["get","head"],
    url: '/orders/id/{order}/invoice/signed',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomerById
* @see app/Http/Controllers/OrderInvoiceController.php:43
* @route '/orders/id/{order}/invoice/signed'
*/
signedCustomerById.url = (args: { order: string | number } | [order: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { order: args }
    }

    if (Array.isArray(args)) {
        args = {
            order: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        order: args.order,
    }

    return signedCustomerById.definition.url
            .replace('{order}', parsedArgs.order.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomerById
* @see app/Http/Controllers/OrderInvoiceController.php:43
* @route '/orders/id/{order}/invoice/signed'
*/
signedCustomerById.get = (args: { order: string | number } | [order: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: signedCustomerById.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomerById
* @see app/Http/Controllers/OrderInvoiceController.php:43
* @route '/orders/id/{order}/invoice/signed'
*/
signedCustomerById.head = (args: { order: string | number } | [order: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: signedCustomerById.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomerById
* @see app/Http/Controllers/OrderInvoiceController.php:43
* @route '/orders/id/{order}/invoice/signed'
*/
const signedCustomerByIdForm = (args: { order: string | number } | [order: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: signedCustomerById.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomerById
* @see app/Http/Controllers/OrderInvoiceController.php:43
* @route '/orders/id/{order}/invoice/signed'
*/
signedCustomerByIdForm.get = (args: { order: string | number } | [order: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: signedCustomerById.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomerById
* @see app/Http/Controllers/OrderInvoiceController.php:43
* @route '/orders/id/{order}/invoice/signed'
*/
signedCustomerByIdForm.head = (args: { order: string | number } | [order: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: signedCustomerById.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

signedCustomerById.form = signedCustomerByIdForm

/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomer
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
export const signedCustomer = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: signedCustomer.url(args, options),
    method: 'get',
})

signedCustomer.definition = {
    methods: ["get","head"],
    url: '/orders/{number}/invoice/signed',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomer
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
signedCustomer.url = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { number: args }
    }

    if (Array.isArray(args)) {
        args = {
            number: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        number: args.number,
    }

    return signedCustomer.definition.url
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomer
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
signedCustomer.get = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: signedCustomer.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomer
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
signedCustomer.head = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: signedCustomer.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomer
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
const signedCustomerForm = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: signedCustomer.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomer
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
signedCustomerForm.get = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: signedCustomer.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::signedCustomer
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
signedCustomerForm.head = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: signedCustomer.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

signedCustomer.form = signedCustomerForm

/**
* @see \App\Http\Controllers\OrderInvoiceController::customer
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
export const customer = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: customer.url(args, options),
    method: 'get',
})

customer.definition = {
    methods: ["get","head"],
    url: '/account/orders/{order}/invoice',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\OrderInvoiceController::customer
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
customer.url = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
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

    return customer.definition.url
            .replace('{order}', parsedArgs.order.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\OrderInvoiceController::customer
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
customer.get = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: customer.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::customer
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
customer.head = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: customer.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::customer
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
const customerForm = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: customer.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::customer
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
customerForm.get = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: customer.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::customer
* @see app/Http/Controllers/OrderInvoiceController.php:31
* @route '/account/orders/{order}/invoice'
*/
customerForm.head = (args: { order: string | number | { public_id: string | number } } | [order: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: customer.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

customer.form = customerForm

/**
* @see \App\Http\Controllers\OrderInvoiceController::staff
* @see app/Http/Controllers/OrderInvoiceController.php:79
* @route '/cpanel/orders/{order}/invoice'
*/
export const staff = (args: { order: number | { id: number } } | [order: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: staff.url(args, options),
    method: 'get',
})

staff.definition = {
    methods: ["get","head"],
    url: '/cpanel/orders/{order}/invoice',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\OrderInvoiceController::staff
* @see app/Http/Controllers/OrderInvoiceController.php:79
* @route '/cpanel/orders/{order}/invoice'
*/
staff.url = (args: { order: number | { id: number } } | [order: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { order: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { order: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            order: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        order: typeof args.order === 'object'
        ? args.order.id
        : args.order,
    }

    return staff.definition.url
            .replace('{order}', parsedArgs.order.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\OrderInvoiceController::staff
* @see app/Http/Controllers/OrderInvoiceController.php:79
* @route '/cpanel/orders/{order}/invoice'
*/
staff.get = (args: { order: number | { id: number } } | [order: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: staff.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::staff
* @see app/Http/Controllers/OrderInvoiceController.php:79
* @route '/cpanel/orders/{order}/invoice'
*/
staff.head = (args: { order: number | { id: number } } | [order: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: staff.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::staff
* @see app/Http/Controllers/OrderInvoiceController.php:79
* @route '/cpanel/orders/{order}/invoice'
*/
const staffForm = (args: { order: number | { id: number } } | [order: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: staff.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::staff
* @see app/Http/Controllers/OrderInvoiceController.php:79
* @route '/cpanel/orders/{order}/invoice'
*/
staffForm.get = (args: { order: number | { id: number } } | [order: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: staff.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::staff
* @see app/Http/Controllers/OrderInvoiceController.php:79
* @route '/cpanel/orders/{order}/invoice'
*/
staffForm.head = (args: { order: number | { id: number } } | [order: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: staff.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

staff.form = staffForm

const OrderInvoiceController = { signedCustomerById, signedCustomer, customer, staff }

export default OrderInvoiceController