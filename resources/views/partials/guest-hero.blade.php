{{-- Professional guest landing page: explains the product before asking for an account. --}}
<section class="landing-hero" id="product" aria-labelledby="landing-title">
    <div class="landing-copy">
        <span class="landing-eyebrow">Personal time accountability</span>
        <h1 id="landing-title">
            See where your time goes.
            <span>Build a day you’re proud of.</span>
        </h1>
        <p class="landing-lede">
            Time Management Pet turns daily activities into clear time blocks, honest efficiency insights,
            and practical goals—so you can stop guessing and start improving.
        </p>
        <div class="landing-actions">
            <a href="{{ route('register') }}" class="landing-button landing-button-primary">
                Create your free account <span aria-hidden="true">→</span>
            </a>
            <a href="#custom-countdown" class="landing-button landing-button-secondary">
                Try the 1-hour timer
            </a>
        </div>
        <p class="landing-assurance">
            <span>Free to start</span><span>No credit card</span><span>Your logs belong to you</span>
        </p>
        <a href="{{ route('login') }}" class="landing-signin">Already have an account? <strong>Sign in</strong></a>
    </div>

    <div class="landing-preview" aria-label="Example dashboard showing time blocks, efficiency, and a goal">
        <div class="preview-topline">
            <div class="preview-brandmark" aria-hidden="true">T</div>
            <div>
                <p>Today at a glance</p>
                <span>A simple view of where the day went</span>
            </div>
            <span class="preview-example">Example day</span>
        </div>

        <div class="preview-summary">
            <div>
                <span class="preview-label">Day efficiency</span>
                <strong>72%</strong>
            </div>
            <div class="preview-goal-status">
                <span class="preview-status-dot"></span>
                <span>On track</span>
            </div>
        </div>
        <div class="preview-efficiency-bar" role="img" aria-label="72 percent productive time, 18 percent neutral time, 10 percent unlogged time">
            <span class="preview-bar-productive" style="width:72%"></span>
            <span class="preview-bar-neutral" style="width:18%"></span>
            <span class="preview-bar-unlogged" style="width:10%"></span>
        </div>
        <div class="preview-legend">
            <span><i class="legend-productive"></i>4h 20m productive</span>
            <span><i class="legend-neutral"></i>1h 05m neutral</span>
            <span><i class="legend-unlogged"></i>35m unlogged</span>
        </div>

        <ul class="preview-blocks">
            <li>
                <time>07:30–09:30</time>
                <div><strong>Deep work · Project proposal</strong><span>2h focused session</span></div>
                <em>Productive</em>
            </li>
            <li>
                <time>10:00–11:00</time>
                <div><strong>AWS study group</strong><span>1h goal-linked learning</span></div>
                <em>Productive</em>
            </li>
            <li>
                <time>12:30–13:15</time>
                <div><strong>Lunch and a proper break</strong><span>45m neutral time</span></div>
                <em>Neutral</em>
            </li>
        </ul>

        <div class="preview-goal">
            <div>
                <span class="preview-label">Current goal</span>
                <strong>AWS certification</strong>
            </div>
            <div class="preview-goal-progress" aria-label="80 percent of goal pace">
                <span>80% pace</span>
                <div><i style="width:80%"></i></div>
            </div>
        </div>
    </div>
</section>

<section class="landing-features" aria-labelledby="features-title">
    <div class="landing-section-heading">
        <span class="landing-kicker">Less friction. More clarity.</span>
        <h2 id="features-title">Everything you need to understand your day</h2>
        <p>No complicated setup or productivity theatre. Just useful signals from the time you actually logged.</p>
    </div>
    <div class="landing-feature-grid">
        <article>
            <span class="landing-feature-number">01</span>
            <h3>Log time your way</h3>
            <p>Record start, end, and activity in seconds. Split mixed activities and classify productive, wasted, or neutral time.</p>
        </article>
        <article>
            <span class="landing-feature-number">02</span>
            <h3>See the honest picture</h3>
            <p>Track efficiency, unlogged gaps, and trends over weeks, months, and years—with scheduled sleep handled fairly.</p>
        </article>
        <article>
            <span class="landing-feature-number">03</span>
            <h3>Connect work to goals</h3>
            <p>Link activities to exams, projects, fitness, or learning goals using keywords, then see pace and progress.</p>
        </article>
        <article>
            <span class="landing-feature-number">04</span>
            <h3>Improve the next day</h3>
            <p>Use your own history to spot patterns, plan the next block, and turn personal rules into gentle reminders.</p>
        </article>
    </div>
</section>

<section class="landing-how" id="how-it-works" aria-labelledby="how-title">
    <div class="landing-section-heading">
        <span class="landing-kicker">A simple feedback loop</span>
        <h2 id="how-title">Understand first. Improve second.</h2>
        <p>Time Management Pet is built around reflection, not pressure.</p>
    </div>
    <ol class="landing-steps">
        <li>
            <span>1</span>
            <div><h3>Log what happened</h3><p>Use quick countdowns or add time blocks manually. Your history stays organized automatically.</p></div>
        </li>
        <li>
            <span>2</span>
            <div><h3>See what it means</h3><p>Review where you focused, where you drifted, and which activities moved your goals forward.</p></div>
        </li>
        <li>
            <span>3</span>
            <div><h3>Make one better decision</h3><p>Adjust tomorrow’s plan with evidence—not guilt. Small, visible improvements compound.</p></div>
        </li>
    </ol>
</section>

<section class="landing-principle" aria-labelledby="principle-title">
    <div>
        <span class="landing-kicker">The ideology</span>
        <h2 id="principle-title">Accountability, not surveillance.</h2>
        <p>The goal is not to fill every hour. It is to understand it.</p>
    </div>
    <ul>
        <li><strong>Fair by design.</strong> Sleep and neutral time such as meals or commuting do not count against you.</li>
        <li><strong>Your definitions.</strong> Choose your categories, goals, schedule, and personal rules.</li>
        <li><strong>Guidance, not judgment.</strong> Trends and suggestions help you decide what to do next.</li>
    </ul>
</section>

<section class="landing-timer-intro" aria-labelledby="timer-intro-title">
    <div>
        <span class="landing-kicker">Try before you sign up</span>
        <h2 id="timer-intro-title">Start with one focused session.</h2>
        <p>Use the simple countdown below. It is the same timer you will find in your dashboard, with a maximum of one hour.</p>
    </div>
    <a href="#custom-countdown" class="landing-button landing-button-secondary">Go to the timer <span aria-hidden="true">↓</span></a>
</section>
