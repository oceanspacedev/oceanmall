<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Auth\AuthenticationException;

/**
 * The account a request acts for was deleted while it waited for the
 * customer (CartLock::holdCustomer()). The request is answered as signed
 * out: 401 to the app, the login page on the web. Nothing it would have
 * written for the customer is: a guest cart it was merging stays the
 * guest's.
 */
final class CustomerGone extends AuthenticationException {}
