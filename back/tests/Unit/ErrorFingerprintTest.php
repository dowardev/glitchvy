<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace Tests\Unit;

use App\Support\ErrorFingerprint;
use PHPUnit\Framework\TestCase;

class ErrorFingerprintTest extends TestCase
{
    public function test_the_same_error_produces_the_same_fingerprint(): void
    {
        $stack = <<<'STACK'
        TypeError: Glitchvy::handle(): Argument #1 ($id) must be of type int, string given
            at App\Http\Controllers\UserController->update (/app/Http/Controllers/UserController.php:42)
            at App\Http\Controllers\Controller->callAction (/app/Http/Controllers/Controller.php:90)
        STACK;

        $first = ErrorFingerprint::compute('TypeError', 'must be of type int, string given', $stack);
        $second = ErrorFingerprint::compute('TypeError', 'must be of type int, string given', $stack);

        $this->assertSame($first, $second);
        $this->assertSame(64, strlen($first));
    }

    public function test_a_different_line_number_keeps_the_group(): void
    {
        $before = <<<'STACK'
        at App\Http\Controllers\UserController->update (/app/Http/Controllers/UserController.php:42)
        at App\Http\Controllers\Controller->callAction (/app/Http/Controllers/Controller.php:90)
        STACK;

        $after = <<<'STACK'
        at App\Http\Controllers\UserController->update (/app/Http/Controllers/UserController.php:57)
        at App\Http\Controllers\Controller->callAction (/app/Http/Controllers/Controller.php:90)
        STACK;

        $this->assertSame(
            ErrorFingerprint::compute('TypeError', 'same message', $before),
            ErrorFingerprint::compute('TypeError', 'same message', $after)
        );
    }

    public function test_a_different_error_type_splits_the_group(): void
    {
        $stack = 'at App\Foo->bar (/app/Foo.php:10)';

        $this->assertNotSame(
            ErrorFingerprint::compute('TypeError', 'message', $stack),
            ErrorFingerprint::compute('ValueError', 'message', $stack)
        );
    }

    public function test_a_different_frame_splits_the_group(): void
    {
        $one = 'at App\Http\Controllers\UserController->update (/app/Http/Controllers/UserController.php:42)';
        $two = 'at App\Http\Controllers\OrderController->update (/app/Http/Controllers/OrderController.php:42)';

        $this->assertNotSame(
            ErrorFingerprint::compute('TypeError', 'message', $one),
            ErrorFingerprint::compute('TypeError', 'message', $two)
        );
    }

    public function test_the_frames_below_the_top_three_do_not_split_the_group(): void
    {
        $top = 'at App\A->run (/app/A.php:10)';
        $middle = 'at App\B->run (/app/B.php:20)';
        $deep = 'at App\Deep->run (/app/Deep.php:30)';
        $deeper = 'at App\Deeper->run (/app/Deeper.php:40)';
        $otherDeeper = 'at App\Other->run (/app/Other.php:50)';

        $this->assertSame(
            ErrorFingerprint::compute('Error', 'message', "$top\n$middle\n$deep\n$deeper"),
            ErrorFingerprint::compute('Error', 'message', "$top\n$middle\n$deep\n$otherDeeper")
        );
    }

    public function test_an_error_without_a_stack_groups_by_its_message(): void
    {
        $first = ErrorFingerprint::compute('NetworkError', 'request to https://api.example.com/v1/users/812 failed');
        $second = ErrorFingerprint::compute('NetworkError', 'request to https://api.example.com/v1/users/913 failed');

        // The id inside the message changes: the same failure of the
        // same endpoint is the same issue.
        $this->assertSame($first, $second);
    }

    public function test_two_messages_without_a_stack_split_the_group(): void
    {
        $this->assertNotSame(
            ErrorFingerprint::compute('NetworkError', 'the api is unreachable'),
            ErrorFingerprint::compute('NetworkError', 'the payment is rejected')
        );
    }

    public function test_the_uuid_and_the_address_of_a_message_do_not_split_the_group(): void
    {
        $first = ErrorFingerprint::compute('Error', 'transaction 3f2a9c11-4f0b-4a1e-9d33-2b7c9f0e1a55 failed at 0x7f2b');
        $second = ErrorFingerprint::compute('Error', 'transaction 8c1d4e22-1111-4a1e-9d33-2b7c9f0e1a55 failed at 0x9a3c');

        $this->assertSame($first, $second);
    }

    public function test_the_php_stack_is_parsed(): void
    {
        $stack = <<<'STACK'
        #0 /app/Http/Controllers/UserController.php(42): App\Http\Controllers\UserController->update(Object(App\Models\User))
        #1 /app/Http/Controllers/Controller.php(90): App\Http\Controllers\Controller->callAction(Object(App\Models\User))
        STACK;

        $other = <<<'STACK'
        #0 /app/Http/Controllers/OrderController.php(42): App\Http\Controllers\OrderController->update(Object(App\Models\Order))
        #1 /app/Http/Controllers/Controller.php(90): App\Http\Controllers\Controller->callAction(Object(App\Models\Order))
        STACK;

        $this->assertNotSame(
            ErrorFingerprint::compute('TypeError', 'must be of type int', $stack),
            ErrorFingerprint::compute('TypeError', 'must be of type int', $other)
        );
    }

    public function test_the_php_stack_keeps_the_group_when_the_line_moves(): void
    {
        $before = '#0 /app/Http/Controllers/UserController.php(42): App\Http\Controllers\UserController->update(Object(App\Models\User))';
        $after = '#0 /app/Http/Controllers/UserController.php(57): App\Http\Controllers\UserController->update(Object(App\Models\User))';

        $this->assertSame(
            ErrorFingerprint::compute('TypeError', 'must be of type int', $before),
            ErrorFingerprint::compute('TypeError', 'must be of type int', $after)
        );
    }

    public function test_the_javascript_stack_is_parsed(): void
    {
        $stack = <<<'STACK'
        TypeError: Cannot read properties of undefined (reading 'id')
            at UserController.update (webpack:///src/views/UserController.js:42:17)
            at VueComponent mounted (webpack:///node_modules/vue/dist/vue.runtime.esm-bundler.js:2988:1)
        STACK;

        $other = <<<'STACK'
        TypeError: Cannot read properties of undefined (reading 'id')
            at OrderController.update (webpack:///src/views/OrderController.js:42:17)
            at VueComponent mounted (webpack:///node_modules/vue/dist/vue.runtime.esm-bundler.js:2988:1)
        STACK;

        $this->assertNotSame(
            ErrorFingerprint::compute('TypeError', 'reading id', $stack),
            ErrorFingerprint::compute('TypeError', 'reading id', $other)
        );
    }

    public function test_the_python_traceback_is_parsed(): void
    {
        $stack = <<<'STACK'
        File "/app/handlers/user.py", line 42, in handler
        File "/app/main.py", line 10, in <module>
        STACK;

        $other = <<<'STACK'
        File "/app/handlers/order.py", line 42, in handler
        File "/app/main.py", line 10, in <module>
        STACK;

        $this->assertNotSame(
            ErrorFingerprint::compute('KeyError', 'missing key', $stack),
            ErrorFingerprint::compute('KeyError', 'missing key', $other)
        );
    }

    public function test_the_go_stack_is_parsed(): void
    {
        $stack = <<<'STACK'
        panic: runtime error: index out of range [3] with length 2

        main.handler(0x4a1b20)
        main.main(0x4a1b80)
        STACK;

        $other = <<<'STACK'
        panic: runtime error: index out of range [3] with length 2

        orders.list(0x4a1b20)
        main.main(0x4a1b80)
        STACK;

        $this->assertNotSame(
            ErrorFingerprint::compute('RuntimeError', 'index out of range', $stack),
            ErrorFingerprint::compute('RuntimeError', 'index out of range', $other)
        );
    }

    public function test_the_go_stack_does_not_fall_back_to_the_message(): void
    {
        $stack = 'main.handler(0x4a1b20)';

        $this->assertNotSame(
            ErrorFingerprint::compute('RuntimeError', 'index out of range', $stack),
            ErrorFingerprint::compute('RuntimeError', 'index out of range', '')
        );
    }

    public function test_the_go_stack_keeps_the_group_when_the_arguments_change(): void
    {
        $this->assertSame(
            ErrorFingerprint::compute('RuntimeError', 'index out of range', 'main.handler(0x4a1b20)'),
            ErrorFingerprint::compute('RuntimeError', 'index out of range', 'main.handler(0x9c3d70)')
        );
    }

    public function test_a_line_that_is_not_a_frame_does_not_join_the_group(): void
    {
        $stack = "RuntimeException\nSomething failed (see the log)";

        $this->assertSame(
            ErrorFingerprint::compute('Error', 'message', $stack),
            ErrorFingerprint::compute('Error', 'message', '')
        );
    }

    public function test_two_messages_without_a_stack_that_differ_in_a_quoted_value_split_the_group(): void
    {
        $this->assertNotSame(
            ErrorFingerprint::compute('Error', "Cannot delete 'invoice'"),
            ErrorFingerprint::compute('Error', "Cannot delete 'subscription'")
        );
    }

    public function test_the_title_names_the_error_and_its_first_frame(): void
    {
        $stack = 'at App\Http\Controllers\UserController->update (/app/Http/Controllers/UserController.php:42)';

        $title = ErrorFingerprint::title('TypeError', 'must be of type int', $stack);

        $this->assertStringStartsWith('TypeError', $title);
        $this->assertStringContainsString('UserController->update', $title);
        $this->assertLessThanOrEqual(255, mb_strlen($title));
    }

    public function test_the_title_of_an_error_without_a_stack_falls_back_to_the_message(): void
    {
        $title = ErrorFingerprint::title('NetworkError', 'the api is unreachable');

        $this->assertStringStartsWith('NetworkError', $title);
        $this->assertStringContainsString('the api is unreachable', $title);
    }
}
