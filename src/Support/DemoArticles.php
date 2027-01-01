<?php

declare(strict_types=1);

namespace Capell\Blog\Support;

/**
 * The articles of the demo's blog, as a small place that rents out desks and meeting rooms would write them. Demo Kit
 * draws the other pages of the same place, so the address, hours and prices here are the ones it shows.
 */
final class DemoArticles
{
    /**
     * @return array<string, array{title: string, summary: string, tags: list<string>, days_ago: int, image: int, content: string}>
     */
    public static function all(): array
    {
        return [
            'first-day' => [
                'title' => 'What to bring on your first day',
                'summary' => 'A laptop, a charger and headphones will do. Here is what is already on the desk, and what happens when you arrive.',
                'tags' => ['Desks', 'Your first visit'],
                'days_ago' => 6,
                'image' => 6,
                'content' => <<<'HTML'
<p>Bring your laptop, its charger and a pair of headphones. Most people need nothing else.</p>
<h2>What we have here</h2>
<p>Every desk has a lamp and two sockets. Wi-Fi, a locker and the printer are included in the price of the day. Tea and coffee are free, and there is a fridge if you bring your lunch.</p>
<h2>When you arrive</h2>
<p>We open at 8am. Come to the front desk at 12 Mill Street and one of us will show you round, which takes about five minutes. Then take any free desk. The ones by the window go first, so come before nine if you want one.</p>
<h2>When you leave</h2>
<p>Empty your locker and pay by card at the front desk. A day costs £14, and we email you the receipt. We lock the door at 6pm.</p>
HTML,
            ],
            'choosing-a-room' => [
                'title' => 'Which meeting room do you need?',
                'summary' => 'We have three small rooms and two large ones. Count the people, then think about what they will be doing.',
                'tags' => ['Meeting rooms'],
                'days_ago' => 20,
                'image' => 7,
                'content' => <<<'HTML'
<p>We have five meeting rooms. Three are small and two are large, and all of them have a table, a screen and a whiteboard.</p>
<h2>Two to four people</h2>
<p>Take a small room, at £12 an hour. It suits an interview, a long phone call or an afternoon with one client. With five people it gets tight.</p>
<h2>Five to twelve people</h2>
<p>Take a large room, at £24 an hour. Twelve can sit round the table. If you want people to work in groups, ten is more comfortable.</p>
<h2>Leave time at both ends</h2>
<p>Book fifteen minutes more than the meeting needs. You can set up the screen before the others come in, and nobody is waiting at the door when you finish.</p>
<p>Send us a message the day before and tell us how many of you there are. We reply the same day.</p>
HTML,
            ],
            'computer-help' => [
                'title' => 'Three things people ask on Thursdays',
                'summary' => 'Computer help is free on Thursdays from 2pm to 4pm. These are the questions we hear most, with the short answers.',
                'tags' => ['Computer help'],
                'days_ago' => 41,
                'image' => 1,
                'content' => <<<'HTML'
<p>Every Thursday from 2pm to 4pm one of us sits down with anyone who brings a laptop. It is free, and you do not have to rent a desk. Three questions come up nearly every week.</p>
<h2>Why is my laptop so slow?</h2>
<p>Restart it first. Many laptops are only ever closed, never switched off. If that does not help, look at how full the disk is: a computer needs some free space to work in.</p>
<h2>Are my photographs safe?</h2>
<p>Only if there are two copies in two places. An external disk that you keep at home is a good start. We can show you how to set one up.</p>
<h2>Is this email real?</h2>
<p>If it asks for a password or a payment, do not use the link in it. Go to the website yourself, or ring the number on the back of your bank card. Bring the message along if you are not sure, and we will look at it together.</p>
HTML,
            ],
        ];
    }
}
