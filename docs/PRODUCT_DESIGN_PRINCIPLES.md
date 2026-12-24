# User Experience First

This is the binding product design contract for PHP Gallery. It applies to the
public website, Admin, Qt-only WinApp, background behavior, and future
applications. All developers and AI agents must follow it when proposing,
implementing, or reviewing a change. The repository's authorization, security,
privacy, and data integrity requirements apply throughout.

**User need → desired user experience → interaction design → architecture →
technical implementation.**

Start with the person's goal, context, constraints, and expected result.
Specify what they should see, understand, and be able to do. Design the
interaction, including interruption and recovery. Then choose the architecture
and implementation that deliver it. Use observations, feedback, and realistic
tasks to test assumptions. Iterate on the experience when the evidence calls for
it. This applies when the change is entirely behind the interface.

## Product principles

1. **User Experience First.** Define the person's goal and desired experience
   before deriving an interaction, architecture, or implementation.
2. **Intent Preservation.** A technical failure leaves the accepted request,
   its target, and its original meaning intact. Keep unresolved work available
   if execution must stop.
3. **User Autonomy.** Automate execution within the accepted intent and its
   verified authority. The latest applicable explicit choice controls recovery.
4. **Calm Technology.** Keep routine progress and recoverable faults visible
   through passive feedback. Ask for attention when it can change the outcome.
5. **Progressive Escalation.** Prevent faults, recover safely, retain and defer
   unresolved work, then request an asynchronous decision. Interrupt immediately
   only when safe progress requires an immediate decision.
6. **Object-Centred Interaction.** Put actions on the gallery, photo, flight,
   or other object they affect. Make browsing, selection, and execution distinct.
7. **Context-Preserving Updates.** Keep the viewport, selection, keyboard focus,
   open Lightbox, and drafts through routine refreshes and recovery.
8. **Preservation without Commitment.** Saving a draft or checkpoint preserves
   work. Approval, publication, and irreversible replacement are separate
   transitions with their own authority.
9. **Granular Reversibility.** Where safe and worthwhile, undo the smallest
   meaningful action while preserving other successful work.
10. **Semantic Consistency.** Keep action names, visual states, and actual
    effects aligned through normal use, interruption, and recovery.

Administrative controls use the built-in Admin appearance in every host.
Public content and explicit public previews use the configured public
appearance. Both contexts use the shared component library.
See the [Admin appearance contract](ADMIN_DESIGN.md#admin-information-density).

## Interaction rules

### Intent and control

- **The user supplies the goal.** Developers own the technical complexity.
  The application manages retries, queues, internal sequencing, and state
  transitions. Expose a decision only when it changes the user's outcome or
  authority.
- **One decision is sufficient.** Carry an accepted instruction through safe
  intermediate states and complete it automatically when its prerequisites are
  verified. Preserve its identity, target, settings, accepted work, and
  continuation across a supported restart when the evidence permits it.
- **Explicit choices take priority.** Keep Pause, Stop, Cancel, Finish, and
  Exit distinct. Honor the newest applicable user choice. Revoke further work
  as soon as the user withdraws it, and show separately when an already
  committed or in-flight operation still has to settle.

### Recovery and protection

- **Handle recoverable faults automatically.** Retry bounded, authorized
  actions, reconcile authoritative outcomes, and restore derived state from
  verified evidence. Resume the same command after the obstacle clears. Safe
  recovery requires zero extra confirmations, repeated commands, or manual
  restarts.
- **Keep automation within verified authority.** Preserve authorization,
  security, privacy, and data protection. An ambiguous mutation stays retained
  until an exact result, authoritative evidence of non-commit, or an applicable
  idempotency contract permits further action. A changed identity, new consent,
  destructive action, or missing proof calls for a precise decision. Explain
  what is preserved and which safe actions are available.
- **Design for forgiveness.** Prevent mistakes with safe defaults, clear
  targets, previews where useful, and validation before side effects. Provide
  Undo or a recoverable holding area where the operation permits it. Preserve
  drafts and original data on refusal or interruption. Ask once before a
  materially irreversible choice and give the safe outcome a clear action.

### Responsiveness and attention

- **Keep independent work available.** Put blocking I/O off the UI event loop.
  Keep navigation, scrolling, status, and safe unrelated actions responsive
  while an operation waits. Serialize genuinely dependent work under its
  existing authority. A deadline or cancelled view never grants a replacement
  owner permission to overlap a still-active writer.
- **Give timely, truthful feedback.** Acknowledge actions promptly and show
  whether work was accepted, is making progress, is waiting, needs a decision,
  or finished. Use an activity indicator when the remaining duration is
  unknown. For a useful wait, name the affected task and show the next retry
  when known. Show completion only when the promised outcome is established.
- **Respect attention.** Prefer passive status in the current surface. Use one
  non-modal notification if a material change needs attention elsewhere.
  Reserve modal interruption for an immediate substantive decision. Coalesce
  an unchanged condition and clear it automatically on recovery. Keep the
  state and any safe next action reachable while the affected task waits.

### Language and presentation

- **Use the person's vocabulary.** Name the affected gallery, photos, flight,
  or other visible object. Explain the impact, available actions, and
  consequences in natural, localized language. Label controls with the
  outcome. Replace vague **Yes**, **No**, and **OK** labels with actions such
  as **Keep originals**, **Remove photos**, or **Cancel upload**.
- **Make interaction consistent and discoverable.** Use the same terms,
  meanings, ordering, and feedback for the same action across surfaces.
  Respect platform conventions, keyboard and assistive technology access, and
  visible focus. Use text or another accessible signal alongside color.
- **Apply progressive disclosure.** Put the common path and its primary action
  in view. Give advanced controls and shortcuts a predictable, labeled place
  that people can reach when they need it. Keep navigation, selection, and
  focus stable when data refreshes or extra detail opens.
- **Keep actions on their objects.** Use the represented object's controls
  for its ordinary actions. Add another entry when it gives people a distinct
  access path, such as a keyboard or assistive technology control.
- **Explain a necessary context change where it happens.** When a selected
  object is removed or its access is withdrawn, keep the remaining workspace
  intact, move focus to the nearest useful state, and explain the impact.
- **Keep diagnostics detailed and separate.** Put correlation IDs, timestamps,
  retry and owner state, safe evidence, and technical errors in logs, Health,
  Activity details, or the support report as appropriate. Redact secrets and
  unnecessary personal data. Show the user-facing result and next step in the
  main interface, with a way to inspect details when needed.

## Conceptual model

Write the terms and transitions a person can recognize. For each changed
journey, identify the object, its visible identity, the current selection,
the exact destination, and the moment an action is accepted or takes effect.
The model must distinguish these steps.

| Transition | What the person can expect |
| --- | --- |
| Browse and inspect | Open a gallery, photo, or flight and see its current state. Navigation and inspection leave its changes uncommitted. |
| Select and edit | Select the object or prepare a draft. The visible selection and draft show what the next command would affect. |
| Preserve and resume | Save an editable draft, queue, or checkpoint so the same work can resume. Its visible status tells the person what has been preserved. |
| Commit or publish | Execute the requested action on the verified object and destination. The named action and its feedback describe the effect. |
| Reverse or resolve | Undo the smallest authorized change or resolve the exact retained item when further evidence or a decision is needed. |

## Implementation invariants

- **Stable intent and authority.** Capture the command, object, destination,
  order when relevant, and authority at admission. A retry or restart uses
  the same verified intent. A newer explicit Pause, Stop, Cancel, target
  choice, or Exit supersedes work under its defined scope.
- **Verified outcomes and separate commitments.** Keep drafts and checkpoints
  separate from committed state. Verify publication and reconcile ambiguous
  outcomes from exact evidence before changing status, reissuing a mutation,
  or discarding original data.
- **Stable view ownership.** Apply updates to the current object and view
  generation. Preserve navigation anchors and unsaved edits. Withdraw stale
  callbacks without releasing a physical worker that still owns resources.
- **Independent and bounded work.** Keep blocking work off the UI owner.
  Bound retries, retained results, and resource admission. Allow unrelated safe
  actions and keep scoped recovery reachable during a held operation.
- **Truthful observable state.** Derive feedback from verified state and actual
  owner lifetime. Make the smallest safe decision available when evidence runs
  out, and retain technical proof in diagnostics.

## Classic Macintosh interaction principles

Apply the following practical rules from Apple Computer's
*Macintosh Human Interface Guidelines*. The source also covers direct
manipulation, recognizable objects, and a close match between a preview and
the delivered result. [Apple, Macintosh Human Interface Guidelines (1992)](https://www.vintageapple.org/inside_r/pdf/Human_Interface_Guidelines_1992.pdf#page=27)

| Principle | Required application in PHP Gallery |
| --- | --- |
| User Control | Give the person ownership of goals and choices. Make ongoing work cancellable or pausable when safe and honor explicit settings across sessions. |
| Modelessness | Leave unrelated work usable during progress and recovery. Keep a necessary mode visible, scoped to the task, and easy to leave. |
| Forgiveness | Provide safe defaults, previews, validation, Undo, or a recoverable alternative suited to the consequence. Preserve editable state when an action is refused. |
| Consistency | Reuse familiar controls, terms, shortcuts, and feedback. Keep shared action meanings consistent across supported frontends within their support scope. |
| Feedback and Dialog | Acknowledge actions promptly. Show progress and outcomes next to the object or action they affect. Ask a clear question only when the person must decide. |
| Perceived Stability | Preserve layout anchors, focus, selection, and context through updates. Make background work and mode changes observable and keep visible work coherent across recovery. |

## Nielsen's ten usability heuristics

Apply all ten when judging a change. The rules below translate the heuristics
into PHP Gallery behavior. [Jakob Nielsen, Ten Usability Heuristics](https://www.nngroup.com/articles/ten-usability-heuristics/)

1. **Visible system status.** Show acceptance, progress, waits, and outcomes in
   time for the person to understand and act.
2. **Match the user's world.** Use familiar objects, words, units, and task
   order. Explain consequences from the person's perspective.
3. **User control and freedom.** Offer a clear way to leave, cancel, or undo a
   mistaken action. Let explicit choices govern subsequent automation.
4. **Consistency and standards.** Follow product and platform conventions and
   give the same action a consistent name and behavior.
5. **Error prevention.** Validate operation, target, and impact before acting.
   Keep defaults safe and offer a preview for easily confused choices.
6. **Recognition over recall.** Show the current selection, available actions,
   and relevant prior decisions at the point of use.
7. **Efficiency and flexibility.** Keep the common workflow direct and expose
   shortcuts or advanced actions for recurring work.
8. **Focused, economical presentation.** Keep task-relevant information
   prominent. Put secondary options and technical detail behind clear entry
   points.
9. **Recognize, diagnose, and recover from errors.** Give the user a plain
   explanation of the impact and useful next steps when intervention is needed.
   Let the application resolve recoverable problems automatically.
10. **Help and documentation.** Provide concise, task-oriented help at the
    point of need. Keep help and user-facing behavior aligned across supported
    interfaces.

## UX acceptance and review

Every feature proposal must describe the intended user outcome and record
measurable UX acceptance criteria before implementation. Apply them to Qt for
all WinApp GUI journeys and maintenance, to affected shared contracts, and to
each affected web or future application surface. WinApp is Qt-only; remove
retired Tk remnants under the [binding policy](WINAPP_GUI_BACKENDS.md#development-and-support-policy).
Implementations and reviews compare observed behavior with the criteria.

Before a significant feature, fix, or refactor, answer these questions in the
proposal, issue, or review evidence.

1. What goal is the person trying to achieve?
2. What mental model will the objects, terms, and transitions create?
3. What will the person see and be able to do when a dependency fails?
4. What can the application prevent, retry, or safely recover by itself?
5. Which exact choice, if any, requires the person's decision?
6. How will drafts, chosen targets, and previous explicit decisions survive?
7. Which invariants have to hold through success, refusal, and recovery?
8. Which tests or observed journeys can prove those outcomes?

| Measure | Required evidence |
| --- | --- |
| Goal and result | State the task in the user's words, starting conditions, and observable success. Check that the real entry point reaches that result. |
| Necessary interactions | Count clicks, taps, keyboard actions, and decisions needed for the task. Record why each consequential decision is necessary. |
| Avoidable interruption | Count unnecessary confirmations, repeated commands, notifications about the same unchanged condition, and manual restarts. A safely recoverable journey has zero unnecessary interactions. |
| Automatic recovery | Exercise a relevant temporary failure and, when supported, interruption or restart. Verify the same intent resumes, original data and authority are preserved, and work completes without duplication. |
| Responsiveness and stability | Observe the affected surface during a held operation. Verify a separate safe action and check that focus, selection, and state remain useful. |
| Context and commitment | Compare the viewport, focus, selection, Lightbox and draft before and after the relevant change. Verify saving a draft leaves publication separate and any supported Undo preserves unrelated work. |
| Comprehension | Inspect the actual messages and controls. Verify that a person can identify the impact, whether action is needed, and the result of each choice without reading technical diagnostics. |

Record which flows were observed, their interaction counts, and the reasons for
any necessary decision. Use the actual interface and the repository's approved
verification paths. Report separate coverage for conditions requiring a real
device, provider, or participant. The acceptance decision depends on whether
people can safely achieve the intended goal with understandable feedback and
appropriate effort. Technical checks support that observed user outcome.

When product goals, security, or technical limits conflict, record the
intended experience, the constraint, the chosen behavior, what remains
available, and how the decision was verified. Keep out-of-scope findings as
future issue candidates with the affected journey and evidence. Apply the
contract within the current task. A documentation change records the rule.
Behavioral acceptance requires relevant implementation and test evidence.

## Primary sources

- Apple Computer, Inc. (1987). The original desktop guide documents familiar
  controls, modeless interaction, and Undo.
  [Human Interface Guidelines: The Apple Desktop Interface](https://felixrunquist.com/apple_human_interface_1987.pdf#page=13)
- Apple Computer, Inc. (1992). Chapter 1 covers the classic interaction
  principles and chapter 3 covers progressive disclosure and involving users.
  [Macintosh Human Interface Guidelines](https://www.vintageapple.org/inside_r/pdf/Human_Interface_Guidelines_1992.pdf#page=27)
- Steve Jobs (1997). The closing discussion explains the design sequence from
  the customer experience back to technical choices.
  [WWDC closing chat, original recording and transcript](https://allaboutstevejobs.com/videos/keynotes/wwdc_1997_closing_chat)
- Jakob Nielsen (1994). The author presents the ten heuristics and their
  publication history.
  [Ten Usability Heuristics for User Interface Design](https://www.nngroup.com/articles/ten-usability-heuristics/).
  [Enhancing the Explanatory Power of Usability Heuristics](https://doi.org/10.1145/191666.191729)
- ISO (2019). The standard describes human-centred design across the
  life cycle of interactive systems.
  [ISO 9241-210](https://www.iso.org/standard/77520.html)
- Mark Weiser and John Seely Brown, Xerox PARC (1995). The original paper
  describes how technology may shift between peripheral and focused attention.
  [Designing Calm Technology](https://calmtech.com/papers/designing-calm-technology)
- Jakob Nielsen (2006). The article applies progressive disclosure to common
  and specialized features.
  [Progressive Disclosure](https://www.nngroup.com/articles/progressive-disclosure/)
- Don Norman (2013). The revised book covers Undo and designing for error in
  chapter 5.
  [The Design of Everyday Things, revised edition](https://jnd.org/books/the-design-of-everyday-things-revised-and-expanded-edition/)
