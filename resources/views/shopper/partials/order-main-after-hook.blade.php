<div class="divide-y divide-gray-200 dark:divide-white/10">
    @livewire('order-allocation-override', ['order' => $order], key('order-allocation-override-'.$order->id))
    <div class="py-4">
        @livewire('order-finance-ops-panel', ['order' => $order], key('order-finance-ops-'.$order->id))
    </div>
    <div class="py-4">
        @livewire('order-payment-transactions', ['order' => $order], key('order-tx-'.$order->id))
    </div>
</div>
