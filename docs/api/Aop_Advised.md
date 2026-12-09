# Interface: Advised

**Full name:** [Azera\Aop\Advised](../../src/Aop/Advised.php)

Marker interface that opts a class into AOP proxy generation.

Implement this on any class that has methods carrying advice attributes
([`Transactional`](Aop_Transactional.md), [`Cache`](Aop_Cache.md), [`Log`](Aop_Log.md), [`Retry`](Aop_Retry.md)). The
[`ProxyFactory`](Aop_ProxyFactory.md) uses it as a fast-path check: a class that does NOT
implement it is instantiated directly, with no reflection beyond the
`ReflectionClass` that DI needs anyway.

```php
class BillingService implements Advised
{
    #[Transactional]
    public function chargeSubscription(Account $a): void { ... }

    #[Cache(ttl: 300)]
    public function loadProfile(User $u): Profile { ... }
}
```

WHY AN INTERFACE AND NOT A CLASS ATTRIBUTE. A class attribute is not
inherited by PHP, so a subclass of an advised class silently fell out of
proxying unless the check walked the parent chain by hand — which it did, in two
places, and which is exactly the kind of rule that holds until someone forgets
it. `is_a($class, Advised::class, true)` answers the same question through the
engine's own inheritance rules, in one call, and cannot be forgotten.

WHY `is_a()` AND NOT `instanceof`. [`AppContext::build()`](AppContext.md#build) decides
before an instance exists: it holds a class name and a `ReflectionClass`, and
`instanceof` needs an object. `is_a($class, Advised::class, true)` is the
class-string form of the same test.

This replaced the `#[Advised]` class attribute. The attribute no longer exists;
a class that still carries `#[Advised]` compiles fine and is simply not proxied,
so an upgrade that misses one class fails at the point of use, not at boot.



---

[Back to the Index ⤴](README.md)
