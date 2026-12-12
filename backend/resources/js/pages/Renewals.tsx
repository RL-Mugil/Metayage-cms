import Projects from "./Projects";

// Renewals reuse the Projects workflow end to end (stages, renewal-paid modal, detail panel);
// the server just scopes the list to service codes REN/RNF.
export default function Renewals() {
  return <Projects section="renewals" />;
}
