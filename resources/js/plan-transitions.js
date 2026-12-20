export function planTransitions(transitions) {
    return {
        transitions,
        add() {
            this.transitions.push({from: '', to: '', timing: 'immediate'});
        },
    };
}

if (typeof window !== 'undefined') {
    window.planTransitions = planTransitions;
}
